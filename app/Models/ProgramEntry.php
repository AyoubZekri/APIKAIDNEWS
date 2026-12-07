<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A member's activity in «الشبكة البرامجية»: weekly — every week on the day of «date» (its first time), until «until»
 * (none: always) — a first slot and how many slots it takes.
 */
class ProgramEntry extends Model
{
    /**
     * other: an activity named by its title only (the add window asks only for it) — the others (shoot تصوير · edit
     * مونتاج · publish نشر · host تقديم · reply رد · prep تحضير / تدريب) kept for the activities written before
     */
    public const TYPES = ['other', 'shoot', 'edit', 'publish', 'host', 'reply', 'prep'];

    public const TYPE_LABELS = ['other' => 'نشاط', 'shoot' => 'تصوير', 'edit' => 'مونتاج', 'publish' => 'نشر', 'host' => 'تقديم', 'reply' => 'رد على الرسائل والتعليقات', 'prep' => 'تحضير وتدريب'];

    protected $fillable = ['template_id', 'season_id', 'date', 'until', 'user_id', 'slot_id', 'span', 'type', 'title', 'alert_offset', 'nature', 'task_id', 'created_by'];

    protected $casts = ['date' => 'date:Y-m-d', 'until' => 'date:Y-m-d', 'span' => 'integer', 'alert_offset' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function slot()
    {
        return $this->belongsTo(ProgramSlot::class, 'slot_id');
    }

    public function season()
    {
        return $this->belongsTo(ProgramSeason::class, 'season_id');
    }

    /** Its slots' group: its template's (a template's activity, or a season's), else the usual grid's (null) */
    public function slotGroup(): ?int
    {
        if ($this->template_id) {
            return $this->template_id;
        }

        return $this->season_id ? $this->season?->template_id : null;
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    /** Its days with something of their own: deleted for that time only, or their task */
    public function occurrences()
    {
        return $this->hasMany(ProgramOccurrence::class, 'entry_id');
    }

    /** Its day in the week starting on $from (Saturday), or null when it does not happen that week */
    public function dayInWeek(\Carbon\CarbonInterface $from): ?\Illuminate\Support\Carbon
    {
        $day = \Illuminate\Support\Carbon::parse($from->toDateString())->addDays(($this->date->dayOfWeek - $from->dayOfWeek + 7) % 7);

        return $this->runsOn($day) ? $day : null;
    }

    /** Does it come on this day (its weekday, from its first day, until its end)? Days deleted for that time are not checked here */
    public function runsOn(\Carbon\CarbonInterface $day): bool
    {
        $d = $day->toDateString();

        return $day->dayOfWeek === $this->date->dayOfWeek
            && $d >= $this->date->toDateString()
            && (!$this->until || $d <= $this->until->toDateString());
    }

    /** What it is called: its title (an old typed one: its type, then its title, «تصوير · الموجز») */
    public function name(): string
    {
        if ($this->type === 'other' || !isset(self::TYPE_LABELS[$this->type])) {
            return $this->title ?: self::TYPE_LABELS['other'];
        }
        $type = self::TYPE_LABELS[$this->type];

        return $this->title ? "{$type} · {$this->title}" : $type;
    }
}
