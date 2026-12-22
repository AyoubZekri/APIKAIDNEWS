<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** «الغيابات»: a member's absence request and its answer (accepted or refused, and why) */
class AbsenceRequest extends Model
{
    public const REASONS = ['sick', 'family', 'admin', 'vacation', 'other'];
    public const REASON_LABEL = ['sick' => 'مرض', 'family' => 'عائلي', 'admin' => 'إداري', 'vacation' => 'عطلة', 'other' => 'آخر'];

    protected $fillable = ['user_id', 'reason', 'start_date', 'end_date', 'half_day', 'note', 'attachment', 'status', 'decided_by', 'decided_at', 'reject_reason'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'half_day' => 'boolean', 'decided_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
