<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A cancelled activity in the program's tray (for the week, or for good), until dragged back or thrown away */
class ProgramParked extends Model
{
    protected $table = 'program_parked';

    protected $fillable = ['user_id', 'slot_id', 'span', 'type', 'title', 'alert_offset', 'nature', 'scope', 'from_date', 'until_date', 'created_by'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'until_date' => 'date:Y-m-d', 'span' => 'integer', 'alert_offset' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
