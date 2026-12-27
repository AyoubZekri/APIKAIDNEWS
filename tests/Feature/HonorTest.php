<?php

namespace Tests\Feature;

use App\Models\Honor;
use App\Models\Role;
use App\Models\User;
use App\Services\Alerts\AlertPusher;
use App\Services\Leaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HonorTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['view' => true, 'add' => true, 'edit' => true, 'delete' => true];

    private const OUTSIDE = [
        'kind' => 'loyalty', 'is_member' => false, 'name' => ' مؤسسة النور ', 'contribution' => 'عتاد',
        'appreciation' => 'درع', 'honored_on' => '2026-12-20',
    ];

    private function as(array $honors): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => 'partial', 'permissions' => json_encode(['honors' => $honors])]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();
        Sanctum::actingAs($user->fresh());

        return $user->fresh();
    }

    public function test_a_member_or_someone_from_outside_is_honoured(): void
    {
        $this->as(self::ALL);
        $member = User::factory()->create();
        $member->forceFill(['first_name' => 'سمير', 'last_name' => 'بلقاسم'])->save();

        $this->postJson('/api/honors/create', [])->assertStatus(422)
            ->assertJsonValidationErrors(['kind', 'is_member', 'contribution', 'appreciation', 'honored_on']);
        $this->postJson('/api/honors/create', ['name' => ''] + self::OUTSIDE)->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/honors/create', ['is_member' => true] + self::OUTSIDE)->assertStatus(422)->assertJsonValidationErrors('member_id');

        $this->postJson('/api/honors/create', self::OUTSIDE)->assertCreated()
            ->assertJsonPath('data.name', 'مؤسسة النور')->assertJsonPath('data.is_member', false)->assertJsonPath('data.date', '2026-12-20');
        $id = $this->postJson('/api/honors/create', ['is_member' => true, 'member_id' => $member->id, 'kind' => 'motivation', 'honored_on' => '2026-12-21'] + self::OUTSIDE)
            ->assertCreated()->assertJsonPath('data.name', 'سمير بلقاسم')->json('data.id');
        $this->getJson('/api/honors/options')->assertOk()->assertJsonFragment(['id' => $member->id, 'name' => 'سمير بلقاسم']);

        // The latest first; the name stays when the member is deleted, and the line can still be edited
        $this->getJson('/api/honors')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $id);
        $member->delete();
        $this->postJson('/api/honors/update', ['id' => $id, 'is_member' => true, 'member_id' => null, 'appreciation' => 'شهادة'] + self::OUTSIDE)
            ->assertOk()->assertJsonPath('data.name', 'سمير بلقاسم')->assertJsonPath('data.appreciation', 'شهادة');
    }

    public function test_each_action_needs_its_right_and_editing_closes_after_ten_minutes(): void
    {
        $this->as(self::ALL);
        $late = $this->postJson('/api/honors/create', self::OUTSIDE)->assertCreated()->json('data.id');

        $this->as([]);
        $this->getJson('/api/honors')->assertForbidden();
        $this->as(['view' => true]);
        $this->getJson('/api/honors')->assertOk();
        $this->getJson('/api/honors/options')->assertForbidden();
        $this->postJson('/api/honors/create', self::OUTSIDE)->assertForbidden();
        $this->postJson('/api/honors/update', ['id' => $late] + self::OUTSIDE)->assertForbidden();
        $this->postJson('/api/honors/delete', ['ids' => [$late]])->assertForbidden();

        $this->travel(11)->minutes();
        $me = $this->as(self::ALL);
        $new = $this->postJson('/api/honors/create', self::OUTSIDE)->assertCreated()->json('data.id');
        $this->postJson('/api/honors/update', ['id' => $late] + self::OUTSIDE)->assertForbidden();
        $this->postJson('/api/honors/delete', ['ids' => [$late, $new]])->assertOk()->assertJsonPath('ids', [$new]);

        // A leader: no limit
        $me->forceFill(['position' => Leaders::POSITION])->save();
        Sanctum::actingAs($me->fresh());
        $this->postJson('/api/honors/delete', ['ids' => [$late]])->assertOk();
        $this->assertSame(0, Honor::count());
    }

    public function test_it_is_recalled_the_day_before(): void
    {
        $me = $this->as(self::ALL);
        $id = $this->postJson('/api/honors/create', self::OUTSIDE)->assertCreated()->json('data.id');
        $keys = fn (User $u) => array_column(AlertPusher::alerts($u, ['honors']), 'key');

        $this->travelTo('2026-12-18 10:00:00');
        $this->assertSame([], $keys($me));
        $this->travelTo('2026-12-19 06:30:00');
        $this->assertSame([], $keys($me));
        $this->travelTo('2026-12-19 08:30:00');
        $this->assertSame(["honor:soon:{$id}:2026-12-20"], $keys($me));
        $this->assertSame([], $keys($this->as([])));

        // Not to the one honoured
        Honor::find($id)->update(['is_member' => true, 'member_id' => $me->id]);
        $this->assertSame([], $keys($me));
    }
}
