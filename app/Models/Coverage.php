<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * «تقويم التغطيات»: a coverage in the grid (as «الشبكة البرامجية»): its day, its member and its time slot, its poster
 * and its name; its appointment's task (external, alerted two hours before), and its evaluation.
 */
class Coverage extends Model
{
    /** Its task's alert: two hours before it starts */
    public const ALERT_BEFORE = 120;

    /** Its state: none (to come), done («تمّت») or cancelled («أُلغيت»); done_at / done_by: when and who set it */
    public const STATES = ['done', 'cancelled'];

    protected $fillable = ['title', 'date', 'user_id', 'slot_id', 'poster_path', 'status', 'done_at', 'done_by', 'note', 'task_id', 'created_by'];

    protected $casts = [
        'date' => 'date',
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
