<?php

namespace Tests\Feature;

use App\Models\ProgramSlot;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CoverageGridTest extends TestCase
{
    use RefreshDatabase;

    private function as(array $coverages): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => 'partial', 'permissions' => json_encode(['coverages' => $coverages])]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();
        Sanctum::actingAs($user->fresh());

        return $user;
    }

    public function test_a_coverage_over_several_slots(): void
    {
        $me = $this->as(['view' => true, 'add' => true, 'edit' => true]);
        $slots = ProgramSlot::ofGroup(null);
        $cell = ['title' => 'ندوة', 'date' => '2027-01-02', 'user_id' => $me->id, 'slot_id' => $slots[0]->id];
        $made = $this->postJson('/api/coverages/create', $cell + ['span' => 3])->assertCreated()
            ->assertJsonPath('data.span', 3)
            ->assertJsonPath('data.from', $slots[0]->start_time)
            ->assertJsonPath('data.to', $slots[2]->end_time)->json('data');
        // Its task: due at its last slot's end
        $this->assertSame('2027-01-02 ' . $slots[2]->end_time, Task::find($made['task_id'])->due_at->format('Y-m-d H:i'));

        // Shortened; then at the day's end: never past the last slot
        $this->postJson('/api/coverages/update', ['id' => $made['id'], 'span' => 2])->assertOk()->assertJsonPath('data.to', $slots[1]->end_time);
        $this->postJson('/api/coverages/update', ['id' => $made['id'], 'slot_id' => $slots->last()->id, 'span' => 5])->assertOk()->assertJsonPath('data.to', $slots->last()->end_time);

        // An older app: no span sent, one slot
        $this->postJson('/api/coverages/create', $cell)->assertCreated()->assertJsonPath('data.span', 1)->assertJsonPath('data.to', $slots[0]->end_time);
        $this->postJson('/api/coverages/create', $cell + ['span' => 0])->assertUnprocessable();
    }

    public function test_the_members_are_put_in_order_from_the_coverages(): void
    {
        User::factory()->count(3)->create();
        $this->as(['view' => true, 'edit' => true]);
        $members = fn () => array_column($this->getJson('/api/coverages?from=2027-01-01&to=2027-01-07')->assertOk()->json('members'), 'id');
        $order = array_reverse($members());
        $this->postJson('/api/program/members/order', ['ids' => $order])->assertOk();
        $this->assertSame($order, $members());

        $this->as(['view' => true]);
        $this->postJson('/api/program/members/order', ['ids' => $order])->assertForbidden();
    }
}
