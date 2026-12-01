<?php

namespace App\Services;

/**
 * The phone notifications (OEO: Firebase, its Android app). KaidNews has no phone app yet: nothing is sent; the calls
 * stay where OEO makes them, ready for when the notifications are set up.
 */
class Push
{
    public static function send(?int $userId, string $title, string $body, array $data = [], ?int $exceptUserId = null): void
    {
        // Not set up yet
    }
}
