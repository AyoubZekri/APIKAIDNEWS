<?php

namespace Tests\Feature;

use App\Models\Meeting;
use App\Models\Role;
use App\Models\User;
use App\Services\Alerts\AlertPusher;
use App\Services\Leaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MeetingTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['view' => true, 'add' => true, 'edit' => true, 'delete' => true];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-29 10:00', Meeting::TZ));
        // A fake key and a fake Google: nothing leaves
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['project_id' => 'p', 'client_email' => 'e', 'private_key' => 'k']));
        config(['services.fcm.credentials' => $path]);
        Cache::put('fcm.access_token', 'fake', 600000);
        Http::fake(['*' => Http::response([])]);
    }

    protected function tearDown(): void
    {
        @unlink(config('services.fcm.credentials'));
        parent::tearDown();
    }

    private function user(array $rights = [], array $more = []): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => 'partial', 'permissions' => json_encode(['meetings' => $rights])]);
        $user = User::factory()->create();
        $user->forceFill($more + ['role_id' => $role->id, 'fcm_token' => 'phone-' . $user->id])->save();

        return $user->fresh();
    }

    private function body(array $members, array $more = []): array
    {
        return $more + ['topic' => ' خطة الشهر ', 'date' => '2026-12-31', 'time' => '09:30', 'member_ids' => array_map(fn (User $u) => $u->id, $members)];
    }

    /** What went to the phones since the last look: [user id => title] */
    private int $looked = 0;

    private function told(): array
    {
        app(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
        $new = Http::recorded()->slice($this->looked);
        $this->looked = Http::recorded()->count();

        return $new->mapWithKeys(fn ($r) => [(int) substr($r[0]['message']['token'], 6) => $r[0]['message']['notification']['title']])->all();
    }

    public function test_a_meeting_is_added_and_seen_by_its_members(): void
    {
        [$boss, $in, $out] = [$this->user(self::ALL), $this->user(), $this->user()];
        Sanctum::actingAs($boss);
        $this->postJson('/api/meetings/create', [])->assertStatus(422)->assertJsonValidationErrors(['topic', 'date', 'time', 'member_ids']);
        $this->postJson('/api/meetings/create', $this->body([$in], ['time' => '25:00']))->assertStatus(422)->assertJsonValidationErrors('time');
        $this->postJson('/api/meetings/create', $this->body([$boss, $in]))->assertCreated()
            ->assertJsonPath('data.topic', 'خطة الشهر')->assertJsonPath('data.date', '2026-12-31')->assertJsonPath('data.time', '09:30')
            ->assertJsonCount(2, 'data.members');
        $this->getJson('/api/meetings')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(3, 'members');

        Sanctum::actingAs($in);
        $this->getJson('/api/meetings')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(0, 'members');
        $this->postJson('/api/meetings/create', $this->body([$in]))->assertForbidden();
        $this->postJson('/api/meetings/delete', ['ids' => [1]])->assertForbidden();

        Sanctum::actingAs($out);
        $this->getJson('/api/meetings')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_leaders_meeting_is_hidden_from_who_is_not_in_it(): void
    {
        $leader = $this->user(self::ALL, ['position' => Leaders::POSITION]);
        [$in, $other] = [$this->user(self::ALL), $this->user(self::ALL)];
        Sanctum::actingAs($leader);
        $id = $this->postJson('/api/meetings/create', $this->body([$leader, $in]))->assertCreated()->json('data.id');

        Sanctum::actingAs($in);
        $this->getJson('/api/meetings')->assertJsonCount(1, 'data');
        Sanctum::actingAs($other);
        $this->getJson('/api/meetings')->assertJsonCount(0, 'data');
        $this->postJson('/api/meetings/update', $this->body([$other], ['id' => $id]))->assertNotFound();
        $this->postJson('/api/meetings/delete', ['ids' => [$id]])->assertOk()->assertJsonCount(0, 'ids');
    }

    public function test_editing_and_deleting_close_after_ten_minutes(): void
    {
        [$boss, $in] = [$this->user(self::ALL), $this->user()];
        Sanctum::actingAs($boss);
        $id = $this->postJson('/api/meetings/create', $this->body([$in]))->json('data.id');
        $this->travel(11)->minutes();
        $this->postJson('/api/meetings/update', $this->body([$in], ['id' => $id]))->assertForbidden();
        $this->postJson('/api/meetings/delete', ['ids' => [$id]])->assertOk()->assertJsonCount(0, 'ids');
        $boss->forceFill(['position' => Leaders::POSITION])->save();
        Sanctum::actingAs($boss->fresh());
        $this->postJson('/api/meetings/delete', ['ids' => [$id]])->assertOk()->assertJsonPath('ids', [$id]);
        $this->assertSame(0, Meeting::count());
        $this->assertDatabaseCount('meeting_user', 0);
    }

    public function test_its_members_are_told_on_their_phones(): void
    {
        [$boss, $a, $b] = [$this->user(self::ALL), $this->user(), $this->user()];
        Sanctum::actingAs($boss);
        $id = $this->postJson('/api/meetings/create', $this->body([$boss, $a]))->json('data.id');
        $this->assertSame([$a->id => 'اجتماع جديد'], $this->told());

        // The same hour: only the new one; another hour: the others too
        $this->postJson('/api/meetings/update', $this->body([$boss, $a, $b], ['id' => $id]))->assertOk();
        $this->assertSame([$b->id => 'اجتماع جديد'], $this->told());
        $this->postJson('/api/meetings/update', $this->body([$a, $b], ['id' => $id, 'time' => '11:00']))->assertOk();
        $this->assertSame([$a->id => 'تغيّر موعد الاجتماع', $b->id => 'تغيّر موعد الاجتماع'], $this->told());
        $this->postJson('/api/meetings/delete', ['ids' => [$id]])->assertOk();
        $this->assertSame([$a->id => 'أُلغي الاجتماع', $b->id => 'أُلغي الاجتماع'], $this->told());

        // One already held: no one is told
        $this->postJson('/api/meetings/create', $this->body([$a], ['date' => '2026-12-28']))->assertCreated();
        $this->assertSame([], $this->told());
    }

    public function test_it_is_reminded_a_day_then_an_hour_before(): void
    {
        [$boss, $in, $out] = [$this->user(self::ALL), $this->user(), $this->user(self::ALL)];
        Sanctum::actingAs($boss);
        $this->postJson('/api/meetings/create', $this->body([$in]))->assertCreated();
        $titles = fn (User $u) => array_column(AlertPusher::alerts($u, ['meetings']), 'title');

        $this->assertSame([], $titles($in));
        Carbon::setTestNow(Carbon::parse('2026-12-30 09:31', Meeting::TZ));
        $this->assertSame(['تذكير باجتماع'], $titles($in));
        $this->assertSame([], $titles($out));
        Carbon::setTestNow(Carbon::parse('2026-12-31 08:45', Meeting::TZ));
        $this->assertSame(['اجتماع خلال 45 دقيقة'], $titles($in));
        Carbon::setTestNow(Carbon::parse('2026-12-31 09:31', Meeting::TZ));
        $this->assertSame([], $titles($in));

        // Added less than a day before: only the hour's
        $this->postJson('/api/meetings/create', $this->body([$in], ['date' => '2026-12-31', 'time' => '20:00']))->assertCreated();
        $this->assertSame([], $titles($in));
    }
}
