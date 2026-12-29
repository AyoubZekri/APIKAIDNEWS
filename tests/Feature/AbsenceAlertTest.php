<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AbsenceAlertTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $rights = []): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => 'partial', 'permissions' => json_encode(['absences' => $rights])]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id, 'fcm_token' => 'phone-' . $user->id])->save();

        return $user->fresh();
    }

    /** The phones told since the start: "token title" */
    private function phones(): array
    {
        app(DeferredCallbackCollection::class)->invoke();

        return Http::recorded()->map(fn ($r) => $r[0]['message']['token'] . ' ' . $r[0]['message']['notification']['title'])->values()->all();
    }

    public function test_a_request_alerts_who_answers_then_its_member(): void
    {
        // A fake key and a fake Google: nothing leaves
        $path = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($path, json_encode(['project_id' => 'p', 'client_email' => 'e', 'private_key' => 'k']));
        config(['services.fcm.credentials' => $path]);
        Cache::put('fcm.access_token', 'fake', 600);
        Http::fake(['*' => Http::response([])]);
        [$boss, $member, $other] = [$this->user(['approve' => true]), $this->user(), $this->user()];
        $count = function (User $u, int $requests, int $answers) {
            Sanctum::actingAs($u);

            return $this->getJson('/api/absences/alerts')->assertOk()->assertJsonCount($requests, 'data.requests')->assertJsonCount($answers, 'data.answers');
        };

        Sanctum::actingAs($member);
        $id = $this->postJson('/api/absences/create', ['reason' => 'موعد طبي', 'start_date' => '2026-12-30'])->assertCreated()->json('data.id');
        $this->assertSame(["phone-{$boss->id} طلب غياب جديد"], $this->phones());
        $count($boss, 1, 0)->assertJsonPath('data.requests.0.reason', 'موعد طبي')->assertJsonPath('data.requests.0.days', 'يوم 2026/12/30');
        $count($member, 0, 0);
        $count($other, 0, 0);

        Sanctum::actingAs($boss);
        $this->postJson('/api/absences/decide', ['ids' => [$id], 'status' => 'approved'])->assertOk();
        $this->assertSame("phone-{$member->id} تم قبول طلب غيابك", $this->phones()[1]);
        $count($boss, 0, 0);
        $count($other, 0, 0);
        $count($member, 0, 1)->assertJsonPath('data.answers.0.status', 'approved');
        $this->travel(4)->days();
        $count($member, 0, 0);
        unlink($path);
    }
}
