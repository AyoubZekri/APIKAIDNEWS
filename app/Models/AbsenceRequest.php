<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** «الغيابات»: a member's absence request and its answer (accepted or refused, and why), or one recorded for them */
class AbsenceRequest extends Model
{
    protected $fillable = ['user_id', 'reason', 'start_date', 'end_date', 'attachment', 'status', 'recorded_by', 'decided_by', 'decided_at', 'reject_reason'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'decided_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function recorder()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function decider()
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
