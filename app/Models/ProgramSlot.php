<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A column of «الشبكة البرامجية»: a time slot of the day */
class ProgramSlot extends Model
{
    protected $fillable = ['label', 'start_time', 'end_time', 'position'];
}
