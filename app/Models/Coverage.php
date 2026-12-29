<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «تقويم التغطيات»: a coverage in the grid (as «الشبكة البرامجية»): its day, its member and its time slot, its poster
 * and its name; its appointment's task (external, alerted two hours before), and its evaluation.
 */
class Coverage extends Model
{
    /** Its reminders (a push, and an alert on the computer): 24 hours, then one hour, before it starts (minutes) */
    public const REMINDERS = [1440, 60];

    /** When it starts: its day, at its slot's start */
    public function startsAt(): Carbon
    {
        $slot = $this->slot ?? ProgramSlot::ofGroup(null)->first();

        return Carbon::parse($this->date->toDateString() . ' ' . ($slot?->start_time ?? '00:00'));
    }

    /** Its next reminder after $now: 24 hours before, else one hour before (both passed: the last, at once) */
    public static function nextReminder(Carbon $start, Carbon $now): Carbon
    {
        foreach (self::REMINDERS as $minutes) {
            $at = $start->copy()->subMinutes($minutes);
            if ($at->gt($now)) {
                return $at;
            }
        }

        return $start->copy()->subMinutes(self::REMINDERS[count(self::REMINDERS) - 1]);
    }

    /** Its state: none (to come), in progress («طور الإنجاز»), done («تمّت») or cancelled («أُلغيت»); done_at / done_by: when and who set it */
    public const STATES = ['in_progress', 'done', 'cancelled'];

    protected $fillable = ['title', 'date', 'user_id', 'slot_id', 'span', 'poster_path', 'status', 'done_at', 'done_by', 'note', 'task_id', 'created_by'];

    protected $casts = [
        'date' => 'date',
        'span' => 'integer',
        'done_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function slot(): BelongsTo
    {
        return $this->belongsTo(ProgramSlot::class, 'slot_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }
}
