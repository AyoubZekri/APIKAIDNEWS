<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A model week of the program (Ramadan, summer…): its own slots and activities, applied as seasons */
class ProgramTemplate extends Model
{
    protected $fillable = ['name', 'color', 'created_by'];

    public function slots()
    {
        return $this->hasMany(ProgramSlot::class, 'template_id')->orderBy('position')->orderBy('id');
    }

    public function entries()
    {
        return $this->hasMany(ProgramEntry::class, 'template_id');
    }

    public function seasons()
    {
        return $this->hasMany(ProgramSeason::class, 'template_id');
    }
}
