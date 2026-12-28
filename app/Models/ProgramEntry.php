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
     * The activity's type, chosen in the add window (as the presentation's program and its notes); other: none (an
     * activity named by its title only)
     */
    public const TYPE_LABELS = [
        'other' => 'نشاط', 'shoot' => 'تصوير', 'edit' => 'مونتاج', 'publish' => 'نشر', 'host' => 'تقديم',
        'reply' => 'رد على الرسائل', 'prep' => 'تحضير', 'training' => 'تدريب', 'writing' => 'معالجة وتحرير',
        'record' => 'تسجيل', 'coverage' => 'تغطية', 'guest' => 'استضافة', 'promo' => 'فيديو إعلاني',
        'gear' => 'متابعة العتاد', 'briefing' => 'Briefing', 'debriefing' => 'Debriefing', 'makeup' => 'وقت بديل',
    ];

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

    /** The type a name begins with (see name()), or «other» */
    public static function typeOfName(?string $name): string
    {
        foreach (self::TYPE_LABELS as $type => $label) {
            if ($type !== 'other' && ($name === $label || str_starts_with((string) $name, "{$label} "))) {
                return $type;
            }
        }

        return 'other';
    }

    /** What it is called: its type, then its title («تصوير · الموجز») */
    public function name(): string
    {
        if ($this->type === 'other' || !isset(self::TYPE_LABELS[$this->type])) {
            return $this->title ?: self::TYPE_LABELS['other'];
        }
        $type = self::TYPE_LABELS[$this->type];

        // «تصوير الموجز»: its type already said
        if ($this->title && str_starts_with($this->title, $type)) {
            return $this->title;
        }

        return $this->title ? "{$type} · {$this->title}" : $type;
    }
}
