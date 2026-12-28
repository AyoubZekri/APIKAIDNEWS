<?php

namespace Tests\Feature;

use App\Models\ProgramEntry;
use App\Models\ProgramSlot;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProgramGridTest extends TestCase
{
    use RefreshDatabase;

    private function as(array $program): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => 'partial', 'permissions' => json_encode(['program' => $program])]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();
        Sanctum::actingAs($user->fresh());

        return $user;
    }

    private function members(): array
    {
        return array_column($this->getJson('/api/program/week?date=2026-12-27')->assertOk()->json('members'), 'id');
    }

    public function test_the_members_are_put_in_order(): void
    {
        $others = User::factory()->count(3)->create()->pluck('id')->all();
        $this->as(['view' => true, 'edit' => true]);
        $order = array_reverse($this->members());
        $this->postJson('/api/program/members/order', ['ids' => $order])->assertOk();
        $this->assertSame($order, $this->members());

        // Only some of them sent: these change places among themselves
        $this->postJson('/api/program/members/order', ['ids' => [$order[2], $order[0]]])->assertOk();
        $this->assertSame([$order[2], $order[1], $order[0], ...array_slice($order, 3)], $this->members());

        // One who joins later: last
        $new = User::factory()->create();
        $this->assertSame($new->id, last($this->members()));

        $this->as(['view' => true]);
        $this->postJson('/api/program/members/order', ['ids' => $others])->assertForbidden();
    }

    public function test_an_activity_over_several_slots_given_to_another_member(): void
    {
        $member = User::factory()->create();
        $me = $this->as(['view' => true, 'add' => true, 'edit' => true]);
        $slots = ProgramSlot::whereNull('template_id')->orderBy('position')->pluck('id');
        $id = $this->postJson('/api/program/entries/create', ['date' => '2027-01-02', 'user_id' => $me->id, 'slot_id' => $slots[0], 'span' => 3, 'title' => 'بث'])
            ->assertCreated()->assertJsonPath('data.span', 3)->json('data.id');
        $this->postJson('/api/program/entries/update', ['id' => $id, 'occurrence' => '2027-01-02', 'user_id' => $member->id, 'slot_id' => $slots[1], 'span' => 2])
            ->assertOk()->assertJsonPath('data.user_id', $member->id)->assertJsonPath('data.span', 2)->assertJsonPath('data.slot_id', $slots[1]);
    }

    public function test_an_activity_has_its_type(): void
    {
        $me = $this->as(['view' => true, 'add' => true, 'edit' => true]);
        $slot = ProgramSlot::whereNull('template_id')->orderBy('position')->value('id');
        $new = ['date' => '2027-01-02', 'user_id' => $me->id, 'slot_id' => $slot];
        foreach (array_keys(ProgramEntry::TYPE_LABELS) as $type) {
            $this->postJson('/api/program/entries/create', $new + ['title' => 'الموجز', 'type' => $type])->assertCreated()->assertJsonPath('data.type', $type);
        }
        $this->postJson('/api/program/entries/create', $new + ['title' => 'الموجز', 'type' => 'unknown'])->assertStatus(422);

        // Its title is optional: named by its type; neither one: refused
        $id = $this->postJson('/api/program/entries/create', $new + ['title' => '', 'type' => 'publish'])->assertCreated()->assertJsonPath('data.title', null)->json('data.id');
        $this->assertSame('نشر', ProgramEntry::find($id)->name());
        $this->postJson('/api/program/entries/update', ['id' => $id, 'title' => 'الأخبار'])->assertOk()->assertJsonPath('data.title', 'الأخبار');
        $this->postJson('/api/program/entries/update', ['id' => $id, 'title' => null])->assertOk()->assertJsonPath('data.title', null);
        $this->postJson('/api/program/entries/create', $new)->assertStatus(422);

        // Changed; left as it is when not sent
        $id = $this->postJson('/api/program/entries/create', $new + ['title' => 'الموجز'])->assertJsonPath('data.type', 'other')->json('data.id');
        $this->postJson('/api/program/entries/update', ['id' => $id, 'type' => 'shoot'])->assertOk()->assertJsonPath('data.type', 'shoot');
        $this->postJson('/api/program/entries/update', ['id' => $id, 'title' => 'الحصاد'])->assertOk()->assertJsonPath('data.type', 'shoot');
        $this->assertSame('تصوير · الحصاد', ProgramEntry::find($id)->name());
        $this->assertSame('تصوير الموجز', (new ProgramEntry(['type' => 'shoot', 'title' => 'تصوير الموجز']))->name());
    }
}
