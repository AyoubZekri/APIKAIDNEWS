<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OwnPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private function as(string $type, array $permissions = []): User
    {
        $role = Role::create(['name' => 'r' . uniqid(), 'type' => $type, 'permissions' => json_encode($permissions)]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();
        Sanctum::actingAs($user->fresh());

        return $user;
    }

    private function send(User $user, ?array $permissions)
    {
        return $this->postJson('/api/users/permissions', ['id' => $user->id, 'permissions' => $permissions === null ? null : json_encode($permissions)]);
    }

    public function test_ones_own_permissions_with_the_roles_right_which_is_kept(): void
    {
        $roles = ['usersAndRoles' => ['view' => true, 'viewRoles' => true, 'editRoles' => true]];

        $me = $this->as('full');
        $this->send($me, $roles + ['bag' => ['view' => false]])->assertOk();
        $this->assertNotNull($me->fresh()->permissions);
        Sanctum::actingAs($me->fresh());
        $this->getJson('/api/bag')->assertForbidden();

        // Never out of the roles by their own hand
        $before = $me->fresh()->permissions;
        $this->send($me, ['bag' => ['view' => true]])->assertStatus(422);
        $this->send($me, ['usersAndRoles' => ['editRoles' => true]])->assertStatus(422);
        $this->assertSame($before, $me->fresh()->permissions);
        // Back to the (full) role
        $this->send($me, null)->assertOk();

        // Without the roles' right: refused
        $other = $this->as('partial', ['bag' => ['view' => true]]);
        $this->send($other, $roles)->assertForbidden();
        $this->assertNull($other->fresh()->permissions);
    }
}
