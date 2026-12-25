<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LongTaskTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_task_takes_up_to_1000_characters(): void
    {
        $role = Role::create(['name' => 'full', 'type' => 'full', 'permissions' => json_encode([])]);
        $user = User::factory()->create();
        $user->forceFill(['role_id' => $role->id])->save();
        Sanctum::actingAs($user->fresh());
        $task = fn (string $title) => ['title' => $title, 'kind' => 'normal', 'nature' => 'internal', 'assignee_id' => $user->id, 'assignee_ids' => [$user->id]];

        $long = str_repeat('م', 1000);
        $this->postJson('/api/tasks/create', $task($long))->assertSuccessful();
        $this->assertDatabaseHas('tasks', ['title' => $long]);
        $this->postJson('/api/tasks/create', $task($long . 'م'))->assertStatus(422)->assertJsonValidationErrors('title');
    }
}
