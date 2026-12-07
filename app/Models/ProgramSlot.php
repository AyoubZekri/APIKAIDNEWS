<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A column of «الشبكة البرامجية»: a time slot of the day */
class ProgramSlot extends Model
{
    protected $fillable = ['template_id', 'label', 'start_time', 'end_time', 'position'];

    /** A group's slots in order: the usual grid's (null), or a template's */
    public static function ofGroup(?int $templateId)
    {
        return self::where('template_id', $templateId)->orderBy('position')->orderBy('id')->get();
    }
}
