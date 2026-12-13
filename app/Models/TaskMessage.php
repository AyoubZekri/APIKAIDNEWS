<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A message in a task's conversation, or a status change written in it (status set) */
class TaskMessage extends Model
{
    protected $fillable = ['task_id', 'user_id', 'body', 'audio_path', 'wave', 'status', 'edited_at'];

    protected $casts = ['edited_at' => 'datetime', 'wave' => 'array'];

    /** A voice message: its file (public/uploads/tasks), removed */
    public function forgetAudio(): void
    {
        if ($this->audio_path) {
            $file = public_path('uploads/tasks/' . basename(parse_url($this->audio_path, PHP_URL_PATH) ?: ''));
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
