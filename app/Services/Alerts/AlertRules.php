<?php

namespace App\Services\Alerts;

use Illuminate\Support\Carbon;

/**
 * The app's alerts (src/View/widget/TaskAlerts/alertRules.ts), worked out on the server for the Android app's
 * Firebase notifications (KaidNews: the tasks): the same rules on the same lists, the same keys (one notification per key), each with
 * the page it opens. Times are the club's (Algeria). Each alert: key, title, heading, detail, link, space.
 * The tasks' new ones, their messages and their appointments' alert time are sent when they happen (TaskController,
 * TaskSchedule::pushArrived), so they are not here.
 */
class AlertRules
{
    private const TZ = 'Africa/Algiers';

    private Carbon $now;

    public function __construct(?Carbon $now = null)
    {
        $this->now = ($now ?? Carbon::now())->copy()->setTimezone(self::TZ);
    }

    // ── Helpers ──

    private function at(?string $value): ?Carbon
    {
        if (!$value) {
            return null;
        }
        try {
            return Carbon::parse($value, self::TZ)->setTimezone(self::TZ);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Whole days from today to the day (0 today, 1 tomorrow, negative past) */
    private function daysTo(?string $value): ?int
    {
        $d = $this->at($value ? substr($value, 0, 10) : null);

        return $d ? (int) round(($d->copy()->startOfDay()->getTimestamp() - $this->now->copy()->startOfDay()->getTimestamp()) / 86400) : null;
    }

    private static function inDays(int $n): string
    {
        return match (true) {
            $n === 0 => 'اليوم',
            $n === 1 => 'غداً',
            $n === 2 => 'بعد يومين',
            $n < 0 => 'منذ أيام',
            default => "بعد {$n} أيام",
        };
    }

    private static function day(?Carbon $d): string
    {
        return $d ? $d->format('Y/m/d') : '';
    }

    private static function when(?Carbon $d): string
    {
        return $d ? $d->format('Y/m/d H:i') : '';
    }

    /** «خلال 3 ساعات» / «خلال 40 دقيقة» */
    private function countdown(Carbon $to): string
    {
        $minutes = max(1, (int) ceil(($to->getTimestamp() - $this->now->getTimestamp()) / 60));

        return $minutes >= 60 ? 'خلال ' . (int) floor($minutes / 60) . ' ساعة' : "خلال {$minutes} دقيقة";
    }

    private function since(?string $value): float
    {
        $d = $this->at($value);

        return $d ? $this->now->getTimestamp() - $d->getTimestamp() : INF;
    }

    private static function clip(?string $text, int $n = 60): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', (string) $text));

        return mb_strlen($t) > $n ? mb_substr($t, 0, $n) . '…' : $t;
    }

    private static function join(array $parts): string
    {
        return implode(' · ', array_filter($parts, fn ($p) => $p !== null && $p !== ''));
    }

    private static function alert(string $key, string $title, string $heading, string $detail, string $link, string $space): array
    {
        return compact('key', 'title', 'heading', 'detail', 'link', 'space');
    }

    // ── Tasks (what the clock brings: late, deadline near; the management's too) ──

    private static function taskOpen(array $t): bool
    {
        return in_array($t['status'] ?? '', ['new', 'in_progress', 'on_hold'], true);
    }

    public function myTasks(array $tasks): array
    {
        $out = [];
        foreach ($tasks as $t) {
            if (!self::taskOpen($t)) {
                continue;
            }
            $due = $this->at($t['due_at'] ?? null);
            $link = "/?task={$t['id']}";
            if ($due && $due->lt($this->now)) {
                $out[] = self::alert("task:late:{$t['id']}:{$t['due_at']}", 'تأخرت مهمة', $t['title'] ?? 'مهمة', 'آخر أجل: ' . self::when($due), $link, 'personal');
            } elseif ($due && !empty($t['seen']) && $due->getTimestamp() - $this->now->getTimestamp() <= 3 * 3600) {
                $out[] = self::alert("task:due:{$t['id']}:{$t['due_at']}", 'اقترب آخر أجل مهمة', $t['title'] ?? 'مهمة', 'آخر أجل: ' . self::when($due), $link, 'personal');
            }
        }

        return $out;
    }

    /** $myName: who created it is not told about its own urgent task */
    public function managerTasks(array $tasks, $me, ?string $myName = null): array
    {
        $out = [];
        foreach ($tasks as $t) {
            // Mine (one of its members): not the management's alert
            $members = array_map(fn ($u) => (string) ($u['id'] ?? ''), $t['assignees'] ?? []);
            if ((string) ($t['assignee']['id'] ?? '') === (string) $me || in_array((string) $me, $members, true) || !self::taskOpen($t)) {
                continue;
            }
            $due = $this->at($t['due_at'] ?? null);
            $alertAt = $this->at($t['alert_at'] ?? null);
            $given = $t['assignee']['name'] ?? 'بلا مكلّف';
            $link = "/?task={$t['id']}";
            $title = $t['title'] ?? 'مهمة';
            if ($due && $due->lt($this->now)) {
                $out[] = self::alert("mtask:late:{$t['id']}:{$t['due_at']}", 'مهمة متأخرة', $title, "{$given} · آخر أجل: " . self::when($due), $link, 'management');
            } elseif (($t['kind'] ?? '') === 'scheduled' && $alertAt && $alertAt->lte($this->now)) {
                $onTheDay = $due && $due->isSameDay($this->now);
                $out[] = self::alert("mtask:alert:{$t['id']}:{$t['alert_at']}:" . ($onTheDay ? 'day' : 'near'), $onTheDay ? 'حان موعد مهمة' : 'اقترب موعد مهمة', $title,
                    self::join([$t['event_label'] ?? '', $given]), $link, 'management');
            } elseif ($due && $due->getTimestamp() - $this->now->getTimestamp() <= 3 * 3600) {
                $out[] = self::alert("mtask:due:{$t['id']}:{$t['due_at']}", 'اقترب آخر أجل مهمة', $title, "{$given} · آخر أجل: " . self::when($due), $link, 'management');
            }
            if (($t['kind'] ?? '') === 'urgent' && !empty($t['assignee']) && empty($t['seen']) && ($t['created_by'] ?? null) !== $myName) {
                $out[] = self::alert("mtask:urgent:{$t['id']}", 'مهمة عاجلة لم يفتحها المكلّف بعد', $title, $t['assignee']['name'] ?? '', $link, 'management');
            }
        }

        return $out;
    }

    // ── «تقويم التغطيات»: each of my coverages, once per reminder (a day before, an hour before… as it says) ──

    /** «قبل يوم» / «قبل ساعتين» / «قبل 30 دقيقة» */
    private static function before(int $minutes): string
    {
        if ($minutes % 1440 === 0) {
            $d = intdiv($minutes, 1440);

            return $d === 1 ? 'يوم' : ($d === 2 ? 'يومين' : "{$d} أيام");
        }
        if ($minutes % 60 === 0) {
            $h = intdiv($minutes, 60);

            return $h === 1 ? 'ساعة' : ($h === 2 ? 'ساعتين' : "{$h} ساعات");
        }

        return "{$minutes} دقيقة";
    }

    public function coverages(array $list): array
    {
        $out = [];
        foreach ($list as $c) {
            $start = $this->at($c['starts_at'] ?? null);
            if (!$start || !empty($c['done']) || $start->lte($this->now)) {
                continue;
            }
            $left = ($start->getTimestamp() - $this->now->getTimestamp()) / 60;
            // The nearest reminder reached: one alert (the earlier ones, if missed, are not sent as well)
            $due = array_values(array_filter(array_map('intval', $c['reminders'] ?? []), fn ($m) => $m > 0 && $left <= $m));
            if (!$due) {
                continue;
            }
            $m = min($due);
            $out[] = self::alert(
                "coverage:{$c['id']}:{$m}:{$c['starts_at']}",
                'اقتراب موعد تغطية',
                $c['title'] ?? 'تغطية',
                self::join([$this->countdown($start), 'الساعة ' . $start->format('H:i'), self::day($start)]),
                "/coverages?date={$start->toDateString()}",
                'management'
            );
        }

        return $out;
    }
}
