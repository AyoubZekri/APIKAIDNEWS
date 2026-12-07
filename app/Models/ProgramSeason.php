<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A template applied from one day to another: its activities copied into the grid then, the usual ones hidden */
class ProgramSeason extends Model
{
    protected $fillable = ['template_id', 'from_date', 'to_date', 'created_by'];

    protected $casts = ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];

    public function template()
    {
        return $this->belongsTo(ProgramTemplate::class, 'template_id');
    }

    public function entries()
    {
        return $this->hasMany(ProgramEntry::class, 'season_id');
    }

    /** The season on that day, if any */
    public static function ofDay(\Carbon\CarbonInterface|string $day): ?self
    {
        $d = is_string($day) ? $day : $day->toDateString();

        return self::where('from_date', '<=', $d)->where('to_date', '>=', $d)->first();
    }
}
