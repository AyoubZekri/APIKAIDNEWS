<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** «الشكاوي والآراء والاقتراحات»: a complaint, an opinion or a suggestion, its state and the answer */
class Feedback extends Model
{
    public const KINDS = ['complaint', 'opinion', 'suggestion'];
    public const STATUSES = ['new', 'in_progress', 'done', 'rejected'];

    protected $table = 'feedbacks';

    protected $fillable = ['kind', 'title', 'body', 'user_id', 'anonymous', 'attachment', 'status', 'reply', 'replied_by', 'replied_at'];

    protected $casts = ['anonymous' => 'boolean', 'replied_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function replier()
    {
        return $this->belongsTo(User::class, 'replied_by');
    }
}
