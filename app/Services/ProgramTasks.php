<?php

namespace App\Services;

use App\Models\ProgramEntry;
use App\Models\ProgramOccurrence;
use App\Models\ProgramSeason;
use App\Models\ProgramSlot;
use App\Models\Task;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Every day a weekly activity of «الشبكة البرامجية» happens is a task of its member on the home page («الرئيسية»):
 * shown from its alert (minutes from the activity's start), its deadline the end of its last slot, of the nature
 * chosen (internal / external / call); a periodic task on the lists. The tasks of the
 * coming seven days are made ahead (with the other periodic tasks, and when an activity changes). Changed: its
 * unfinished tasks follow; deleted (one day or from a day on): those days' unfinished tasks go too.
 *
 * A template's activities have no tasks; in a season (a template applied for a time), only the season's activities
 * have tasks — the usual ones have none on those days.
 */
class ProgramTasks
{
    /** How many days ahead the tasks are made */
    private const AHEAD = 7;

    /** The tasks of every activity's coming days (today and the next six) */
    public static function generate(?Carbon $today = null): void
    {
        $today = ($today ?? TaskSchedule::localNow())->copy()->startOfDay();
        $last = $today->copy()->addDays(31); // an alert may come up to a month before
        ProgramEntry::with('occurrences')
            ->whereNull('template_id')
            ->where('date', '<=', $last->toDateString())
            ->where(fn ($q) => $q->whereNull('until')->orWhere('until', '>=', $today->toDateString()))
            ->get()
            ->each(fn (ProgramEntry $e) => self::ensureAhead($e, $today));
    }

    /** One activity's coming days: a task for each one without one */
    public static function ensureAhead(ProgramEntry $entry, ?Carbon $today = null): void
    {
        if ($entry->template_id) {
            return;
        }
        $today = ($today ?? TaskSchedule::localNow())->copy()->startOfDay();
        $slots = self::slots($entry->slotGroup());
        // Its tasks are made in time for their alert (a week ahead at least)
        $ahead = max(self::AHEAD, (int) ceil(max(0, -(int) $entry->alert_offset) / 1440) + 1);
        for ($i = 0; $i < $ahead; $i++) {
            $day = $today->copy()->addDays($i);
            if (!$entry->runsOn($day) || self::hidden($entry, $day)) {
                continue;
            }
            $occ = $entry->occurrences->first(fn ($o) => $o->date->toDateString() === $day->toDateString());
            if ($occ && ($occ->skipped || $occ->task_id)) {
                continue;
            }
            self::make($entry, $day, $occ, $slots);
        }
    }

    /** Changed (title, member, time, day): its unfinished tasks from today on follow, then the missing ones are made */
    public static function resync(ProgramEntry $entry): void
    {
        if ($entry->template_id) {
            return;
        }
        $entry->load('occurrences.task');
        $today = TaskSchedule::localNow()->startOfDay();
        $slots = self::slots($entry->slotGroup());
        foreach ($entry->occurrences as $occ) {
            if ($occ->date->lt($today) || !$occ->task || !$occ->task->isOpen()) {
                continue;
            }
            if ($occ->skipped || !$entry->runsOn($occ->date) || self::hidden($entry, $occ->date)) {
                $occ->task->forceDelete();
                continue;
            }
            $occ->task->update(self::fields($entry, $occ->date, $slots));
        }
        self::ensureAhead($entry->load('occurrences'), $today);
    }

    /** Deleted on one day: that day's unfinished task goes */
    public static function forgetDay(ProgramEntry $entry, Carbon $day): void
    {
        $occ = $entry->occurrences()->whereDate('date', $day->toDateString())->first();
        $task = $occ?->task_id ? Task::find($occ->task_id) : null;
        if ($task && $task->isOpen()) {
            $task->forceDelete();
        }
    }

    /** Deleted from a day on (null: altogether): those days' unfinished tasks go */
    public static function forgetFrom(ProgramEntry $entry, ?Carbon $day = null): void
    {
        $entry->occurrences()
            ->when($day, fn ($q) => $q->whereDate('date', '>=', $day->toDateString()))
            ->with('task')->get()
            ->each(function (ProgramOccurrence $occ) {
                if ($occ->task && $occ->task->isOpen()) {
                    $occ->task->forceDelete();
                }
            });
    }

    /** Its start (its first slot) and its end (the end of its last slot) on that day */
    public static function times(ProgramEntry $entry, Carbon $day, ?Collection $slots = null): array
    {
        $slots ??= self::slots($entry->slotGroup());
        $i = $slots->search(fn ($s) => $s->id === $entry->slot_id);
        $i = $i === false ? 0 : $i;
        $first = $slots[$i] ?? $entry->slot;
        $last = $slots[min($i + max(1, $entry->span) - 1, $slots->count() - 1)] ?? $first;
        $d = $day->toDateString();

        return [Carbon::parse("{$d} {$first->start_time}"), Carbon::parse("{$d} {$last->end_time}")];
    }

    private static function slots(?int $group = null): Collection
    {
        return ProgramSlot::ofGroup($group);
    }

    /** A usual activity on a day of a season: hidden then (no task) */
    public static function hidden(ProgramEntry $entry, \Carbon\CarbonInterface $day): bool
    {
        if ($entry->season_id || $entry->template_id) {
            return false;
        }

        return self::seasonOn($day->toDateString()) !== null;
    }

    /** The season of a day (remembered for the request) */
    private static array $seasonOf = [];

    public static function seasonOn(string $day): ?ProgramSeason
    {
        if (!array_key_exists($day, self::$seasonOf)) {
            self::$seasonOf[$day] = ProgramSeason::ofDay($day);
        }

        return self::$seasonOf[$day];
    }

    /** The seasons changed: the days are looked up again */
    public static function forgetSeasons(): void
    {
        self::$seasonOf = [];
    }

    private static function fields(ProgramEntry $entry, Carbon $day, Collection $slots): array
    {
        [$start, $end] = self::times($entry, $day, $slots);

        return [
            'title' => $entry->name(),
            'assignee_id' => $entry->user_id,
            'event_label' => $day->format('Y/m/d') . ' · ' . $start->format('H:i') . '–' . $end->format('H:i'),
            'alert_at' => $start->copy()->addMinutes((int) $entry->alert_offset)->format('Y-m-d H:i:s'),
            'due_at' => $end->format('Y-m-d H:i:s'),
            'nature' => $entry->nature ?: 'internal',
        ];
    }

    private static function make(ProgramEntry $entry, Carbon $day, ?ProgramOccurrence $occ, Collection $slots): void
    {
        $task = Task::create(self::fields($entry, $day, $slots) + [
            'kind' => 'scheduled',
            'created_by' => $entry->created_by,
            'source_ref' => 'program:' . $entry->id,
            'status' => 'new',
        ]);
        if ($occ) {
            $occ->update(['task_id' => $task->id]);
        } else {
            $entry->occurrences()->create(['date' => $day->toDateString(), 'task_id' => $task->id]);
        }
        $entry->unsetRelation('occurrences');
        $entry->load('occurrences');
    }
}
