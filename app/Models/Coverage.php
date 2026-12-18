<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** «تقويم التغطيات»: a coverage on its day, who covers it, its reminders and its evaluation */
class Coverage extends Model
{
    /** Reminded a day and an hour before, unless changed */
    public const DEFAULT_REMINDERS = [1440, 60];

    protected $fillable = ['title', 'starts_at', 'poster_path', 'reminders', 'done', 'done_at', 'done_by', 'note', 'created_by'];

    protected $casts = [
        'starts_at' => 'datetime',
        'done_at' => 'datetime',
        'done' => 'boolean',
        'reminders' => 'array',
    ];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'coverage_user');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }
}
