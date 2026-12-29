<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** «الاجتماعات»: one meeting. Its day and hour are Algeria's, kept as written */
class Meeting extends Model
{
    public const TZ = 'Africa/Algiers';

    protected $fillable = ['topic', 'date', 'time', 'created_by'];

    protected $casts = ['date' => 'date:Y-m-d'];

    public function members()
    {
        return $this->belongsToMany(User::class);
    }

    public function startsAt(): Carbon
    {
        return Carbon::parse($this->date->format('Y-m-d') . ' ' . $this->time, self::TZ);
    }

    /** «2026/12/30 · 09:30» */
    public function whenText(): string
    {
        return $this->date->format('Y/m/d') . ' · ' . $this->time;
    }
}
