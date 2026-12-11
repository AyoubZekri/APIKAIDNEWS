<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;

/**
 * The members whose post is «القائد»: their tasks, appointments and program activities are theirs alone. No one else
 * sees them (the home page, the appointments, the program's grid, the alerts, a task's messages), whatever rights
 * they have.
 */
class Leaders
{
    public const POSITION = 'القائد';

    /** The leaders hidden from this user: every leader but themself */
    public static function hiddenFor(User|int|null $user): array
    {
        $me = $user instanceof User ? (int) $user->id : (int) $user;

        return User::where('position', self::POSITION)->pluck('id')
            ->map(fn ($id) => (int) $id)->reject(fn ($id) => $id === $me)->values()->all();
    }

    /** A query of tasks: none given to a leader hidden from this user */
    public static function limitTasks($query, User|int|null $user)
    {
        $hidden = self::hiddenFor($user);
        if (!$hidden) {
            return $query;
        }

        $me = $user instanceof User ? (int) $user->id : (int) $user;

        // Unless this user is given it too: a task they share with a leader stays theirs
        return $query->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereNotIn('assignee_id', $hidden)->whereDoesntHave('members', fn ($m) => $m->whereIn('users.id', $hidden)))
            ->orWhere('assignee_id', $me)
            ->orWhereHas('members', fn ($m) => $m->where('users.id', $me)));
    }

    /** Is this task given to a leader hidden from this user? */
    public static function hides(Task $task, User|int|null $user): bool
    {
        $hidden = self::hiddenFor($user);
        $me = $user instanceof User ? (int) $user->id : (int) $user;
        $members = [(int) $task->assignee_id, ...$task->memberIds()];
        if (in_array($me, $members, true)) {
            return false;
        }

        return $hidden && array_intersect($members, $hidden);
    }
}
