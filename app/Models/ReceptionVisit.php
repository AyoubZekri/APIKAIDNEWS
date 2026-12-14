<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A visitor announced by the reception desk to a member, and the member's answer */
class ReceptionVisit extends Model
{
    protected $fillable = ['visitor_name', 'origin', 'reason', 'member_id', 'created_by', 'status', 'reply', 'answered_at', 'reminded_at'];

    protected function casts(): array
    {
        return ['answered_at' => 'datetime', 'reminded_at' => 'datetime'];
    }

    public function member()
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
