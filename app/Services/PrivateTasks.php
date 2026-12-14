<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;

/**
 * «مهمة خاصة»: a private task is seen only by its members, the one who gave it, and the leaders (القائد) — no one
 * else, whatever rights they have (the home page, its messages, its alerts).
 */
class PrivateTasks
{
    /** A query of tasks: the private ones only for those who may see them */
    public static function limit($query, ?User $user)
    {
        if (Leaders::isLeader($user)) {
            return $query;
        }
        $me = (int) $user?->id;

        return $query->where(fn ($q) => $q
            ->where('is_private', false)
            ->orWhere('created_by', $me)
            ->orWhere('assignee_id', $me)
            ->orWhereHas('members', fn ($m) => $m->where('users.id', $me)));
    }

    /** Is this private task hidden from this user? */
    public static function hides(Task $task, User|int|null $user): bool
    {
        if (!$task->is_private) {
            return false;
        }
        $user = $user instanceof User ? $user : ($user ? User::find($user) : null);
        if (!$user || Leaders::isLeader($user)) {
            return !$user;
        }
        $me = (int) $user->id;

        return !in_array($me, [(int) $task->created_by, (int) $task->assignee_id, ...$task->memberIds()], true);
    }
}
