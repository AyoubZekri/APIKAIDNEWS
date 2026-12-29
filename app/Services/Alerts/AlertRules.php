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

    /** A day's alert comes in the morning, not at midnight */
    private const DAY_HOUR = 8;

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
        // A long task's text short, so what comes after it stays in the notification
        $heading = \Illuminate\Support\Str::limit($heading, 90);

        return compact('key', 'title', 'heading', 'detail', 'link', 'space');
    }

    // ── Equipment lent outside: its return day came (told once, then it stays until all is back) ──

    public function equipmentDue(array $loans): array
    {
        $out = [];
        foreach ($loans as $l) {
            $day = $this->at($l['due_back'] ?? null);
            if (!$day || $this->now->lt($day->copy()->setTime(self::DAY_HOUR, 0))) {
                continue;
            }
            $out[] = self::alert("equip:back:{$l['id']}:{$l['due_back']}", 'حان إرجاع عتاد', $l['external_name'] ?? '',
                self::join([self::clip($l['items'] ?? ''), self::day($day)]), "/equipment-operations?operation={$l['id']}", 'management');
        }

        return $out;
    }

    // ── Meetings: a day before, then an hour before (the invitation itself is sent when it is added) ──

    /** @param iterable<\App\Models\Meeting> $meetings the ones this user is in */
    public function meetings(iterable $meetings): array
    {
        $out = [];
        foreach ($meetings as $m) {
            $start = $m->startsAt();
            $left = $start->getTimestamp() - $this->now->getTimestamp();
            if ($left <= 0 || $left > 86400) {
                continue;
            }
            $when = $m->whenText();
            if ($left <= 3600) {
                $out[] = self::alert("meet:hour:{$m->id}:{$when}", 'اجتماع ' . $this->countdown($start), $m->topic, $when, '/meetings', 'personal');
            } elseif ($start->getTimestamp() - $m->updated_at->getTimestamp() > 86400) {
                // Added (or moved) less than a day before: its members were just told
                $out[] = self::alert("meet:day:{$m->id}:{$when}", 'تذكير باجتماع', $m->topic, $when, '/meetings', 'personal');
            }
        }

        return $out;
    }

    // ── «سجلّ الوفاء والتحفيز» at every meeting (for who sees the register): a day before, an hour before, then during it ──

    /** @param array $meetings id, topic, date and time of each */
    public function honorMeetings(array $meetings): array
    {
        $out = [];
        foreach ($meetings as $m) {
            $start = $this->at(($m['date'] ?? '') . ' ' . ($m['time'] ?? ''));
            $left = $start ? $start->getTimestamp() - $this->now->getTimestamp() : INF;
            if ($left > 86400 || $left <= -2 * 3600) {
                continue;
            }
            [$stage, $title, $detail] = match (true) {
                $left <= 0 => ['live', 'سجلّ الوفاء والتحفيز: الاجتماع جارٍ الآن', 'سجّل التكريمات'],
                $left <= 3600 => ['hour', 'سجلّ الوفاء والتحفيز: اجتماع ' . $this->countdown($start), 'حضّر التكريمات'],
                default => ['day', 'سجلّ الوفاء والتحفيز: اجتماع قريب', 'حضّر التكريمات'],
            };
            $out[] = self::alert("honor:{$stage}:{$m['id']}:{$start->format('Y-m-d H:i')}", $title, $m['topic'] ?? 'اجتماع',
                self::join([self::when($start), $detail]), '/honors', 'management');
        }

        return $out;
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
            $cv = !empty($t['coverage']);
            // A voice appointment: its own reminders (24 hours and one hour before), no «deadline near»
            $ap = !empty($t['appointment']);
            if ($due && $due->lt($this->now)) {
                $out[] = self::alert("task:late:{$t['id']}:{$t['due_at']}", $cv ? 'تأخر موعد تغطية' : ($ap ? 'فات الموعد' : 'تأخرت مهمة'), $t['title'] ?? 'مهمة', 'آخر أجل: ' . self::when($due), $link, 'personal');
            } elseif (!$ap && $due && !empty($t['seen']) && $due->getTimestamp() - $this->now->getTimestamp() <= 3 * 3600) {
                $out[] = self::alert("task:due:{$t['id']}:{$t['due_at']}", $cv ? 'اقترب موعد تغطية' : 'اقترب آخر أجل مهمة', $t['title'] ?? 'مهمة', 'آخر أجل: ' . self::when($due), $link, 'personal');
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
            // A coverage's appointment: «تغطية»
            $cv = !empty($t['coverage']);
            $ap = !empty($t['appointment']);
            if ($due && $due->lt($this->now)) {
                $out[] = self::alert("mtask:late:{$t['id']}:{$t['due_at']}", $cv ? 'تأخر موعد تغطية' : ($ap ? 'فات الموعد' : 'مهمة متأخرة'), $title, "{$given} · آخر أجل: " . self::when($due), $link, 'management');
            } elseif ((($t['kind'] ?? '') === 'scheduled' || $ap) && $alertAt && $alertAt->lte($this->now)) {
                $onTheDay = $due && $due->isSameDay($this->now);
                $out[] = self::alert("mtask:alert:{$t['id']}:{$t['alert_at']}:" . ($onTheDay ? 'day' : 'near'), $onTheDay ? ($cv ? 'حان موعد تغطية' : ($ap ? 'اليوم موعد' : 'حان موعد مهمة')) : ($cv ? 'اقترب موعد تغطية' : ($ap ? 'اقترب موعد' : 'اقترب موعد مهمة')), $title,
                    self::join([$t['event_label'] ?? '', $given]), $link, 'management');
            } elseif (!$ap && $due && $due->getTimestamp() - $this->now->getTimestamp() <= 3 * 3600) {
                $out[] = self::alert("mtask:due:{$t['id']}:{$t['due_at']}", $cv ? 'اقترب موعد تغطية' : 'اقترب آخر أجل مهمة', $title, "{$given} · آخر أجل: " . self::when($due), $link, 'management');
            }
            if (($t['kind'] ?? '') === 'urgent' && !empty($t['assignee']) && empty($t['seen']) && ($t['created_by'] ?? null) !== $myName) {
                $out[] = self::alert("mtask:urgent:{$t['id']}", 'مهمة عاجلة لم يفتحها المكلّف بعد', $title, $t['assignee']['name'] ?? '', $link, 'management');
            }
        }

        return $out;
    }
}
