<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One day of a weekly activity: deleted for that time only (skipped), and its task */
class ProgramOccurrence extends Model
{
    protected $fillable = ['entry_id', 'date', 'skipped', 'task_id'];

    protected $casts = ['date' => 'date:Y-m-d', 'skipped' => 'boolean'];

    public function entry()
    {
        return $this->belongsTo(ProgramEntry::class, 'entry_id');
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }
}
