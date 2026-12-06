<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One task for several members: every member a task (or an appointment) is given to, each with when they opened it and
 * read its conversation. tasks.assignee_id stays its first member; the members already given a task are written here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_assignees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('seen_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['task_id', 'user_id']);
        });

        DB::table('tasks')->whereNotNull('assignee_id')->orderBy('id')->select(['id', 'assignee_id', 'assignee_seen_at', 'assignee_read_at'])
            ->chunk(500, function ($tasks) {
                DB::table('task_assignees')->insertOrIgnore($tasks->map(fn ($t) => [
                    'task_id' => $t->id, 'user_id' => $t->assignee_id,
                    'seen_at' => $t->assignee_seen_at, 'read_at' => $t->assignee_read_at,
                    'created_at' => now(), 'updated_at' => now(),
                ])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_assignees');
    }
};
