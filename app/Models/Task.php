<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A task given to one member, or an appointment (is_template) that creates tasks: on an event, or periodically */
class Task extends Model
{
    /**
     * Deleted from the home page: only marked (deleted_at), so what made it (the programme, a periodic appointment, a
     * birthday) does not make it again. The appointments themselves (templates) and the tasks an activity's change
     * replaces are erased for good (forceDelete).
     */
    use SoftDeletes;

    /** normal, urgent, a voice note (dictated with the microphone), or an appointment (scheduled) */
    public const KINDS = ['normal', 'urgent', 'voice', 'scheduled'];
    /** Given at once with no deadline: only what to do, who, and its nature */
    public const NO_DEADLINE = ['urgent', 'voice'];
    public const NATURES = ['internal', 'external', 'call'];
    public const STATUSES = ['new', 'in_progress', 'on_hold', 'done', 'cancelled'];
    /** birthday: every member's birthday (yearly) — KaidNews has no other events (OEO: match, training, travel, meeting) */
    public const EVENTS = ['birthday'];

    /** The appointments done once, on a date of their own: a programme, and a one-time appointment */
    public const DATED = ['once', 'single'];

    /** A voice appointment («موعد»): its deadline is its time, reminded (push and alert) 24 hours and one hour before */
    public const VOICE_APPOINTMENT = 'voice:appointment';

    protected $fillable = [
        'title', 'details', 'audio_path', 'kind', 'nature', 'is_private', 'assignee_id', 'created_by',
        'is_template', 'schedule', 'event_type', 'repeat', 'repeat_day', 'once_at', 'alert_offset', 'due_offset', 'last_run_on',
        'template_id', 'source_ref', 'event_label', 'alert_at', 'due_at', 'status', 'done_at',
        'assignee_seen_at', 'assignee_read_at', 'managers_read_at', 'pushed_at',
    ];

    protected $casts = [
        'is_template' => 'boolean',
        'is_private' => 'boolean',
        'repeat_day' => 'integer',
        'alert_offset' => 'integer',
        'due_offset' => 'integer',
        'last_run_on' => 'date',
        'once_at' => 'datetime',
        'alert_at' => 'datetime',
        'due_at' => 'datetime',
        'done_at' => 'datetime',
        'assignee_seen_at' => 'datetime',
        'assignee_read_at' => 'datetime',
        'managers_read_at' => 'datetime',
        'pushed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // A voice note's recording goes with it
        static::deleting(fn (Task $task) => $task->forgetAudio());
        // Its member set by itself (the programme, an appointment's task, a single member): its members follow — the
        // only one when it had at most one, added to the others when it already had several
        static::saved(function (Task $task) {
            if (!$task->assignee_id || (!$task->wasRecentlyCreated && !$task->wasChanged('assignee_id'))) {
                return;
            }
            $ids = $task->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            if (in_array((int) $task->assignee_id, $ids, true)) {
                return;
            }
            count($ids) <= 1 ? $task->members()->sync([(int) $task->assignee_id]) : $task->members()->attach((int) $task->assignee_id);
        });
    }

    /** Every member it is given to (one task for all of them), with when each opened it and read its conversation */
    public function members()
    {
        return $this->belongsToMany(User::class, 'task_assignees')->withPivot(['seen_at', 'read_at'])->withTimestamps();
    }

    /**
     * Given to these members (the first one is assignee_id): the ones still there keep when they opened and read it.
     * Returns the members added.
     */
    public function setMembers(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $before = $this->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
        if ((int) $this->assignee_id !== $ids[0]) {
            $this->updateQuietly(['assignee_id' => $ids[0]]);
        }
        $this->members()->sync($ids);
        $this->unsetRelation('members');

        return array_values(array_diff($ids, $before));
    }

    /** Its members' ids (the first one first) */
    public function memberIds(): array
    {
        $ids = ($this->relationLoaded('members') ? $this->members : $this->members()->get())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $first = (int) $this->assignee_id;

        return $first ? array_values(array_unique([$first, ...$ids])) : $ids;
    }

    /** The voice note's recording file (public/uploads/tasks), removed */
    public function forgetAudio(): void
    {
        if (!$this->audio_path) {
            return;
        }
        $file = public_path('uploads/tasks/' . basename(parse_url($this->audio_path, PHP_URL_PATH)));
        if (is_file($file)) {
            @unlink($file);
        }
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function template()
    {
        return $this->belongsTo(Task::class, 'template_id');
    }

    /** The tasks an appointment created */
    public function children()
    {
        return $this->hasMany(Task::class, 'template_id');
    }

    public function messages()
    {
        return $this->hasMany(TaskMessage::class);
    }

    public function lastMessage()
    {
        return $this->hasOne(TaskMessage::class)->latestOfMany();
    }

    /** One of the members it is given to */
    public function isAssignee(?User $user): bool
    {
        return $user !== null && in_array((int) $user->id, $this->memberIds(), true);
    }

    /** Still to do: not done, not cancelled */
    public function isOpen(): bool
    {
        return in_array($this->status, ['new', 'in_progress', 'on_hold'], true);
    }
}
