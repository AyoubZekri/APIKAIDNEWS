<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * "Has anything changed?" for the reception, without the database (as ChatVersion): one number per member (a visitor
 * for them) and one for the desk (an answer, a new visitor). The apps ask it every few seconds and fetch only when it moves.
 */
class ReceptionVersion
{
    public static function member(int $userId): int
    {
        return (int) Cache::store('file')->get("reception.member.{$userId}", 0);
    }

    public static function desk(): int
    {
        return (int) Cache::store('file')->get('reception.desk', 0);
    }

    /** A visit changed: its member's number and the desk's move */
    public static function bump(?int $memberId): void
    {
        $now = (int) floor(microtime(true) * 1000);
        if ($memberId) {
            Cache::store('file')->put("reception.member.{$memberId}", $now, now()->addDays(30));
        }
        Cache::store('file')->put('reception.desk', $now, now()->addDays(30));
    }
}
