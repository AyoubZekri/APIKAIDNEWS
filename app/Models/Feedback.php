<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** «الانشغالات»: a complaint, a suggestion or a request, its state and the answer */
class Feedback extends Model
{
    // «opinion»: no longer offered, kept for the old ones (and for the phones not updated yet)
    public const KINDS = ['complaint', 'suggestion', 'request', 'opinion'];
    public const STATUSES = ['new', 'in_progress', 'done', 'rejected'];

    protected $table = 'feedbacks';

    protected $fillable = ['kind', 'body', 'user_id', 'attachment', 'status', 'reply', 'replied_by', 'replied_at'];

    protected $casts = ['replied_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function replier()
    {
        return $this->belongsTo(User::class, 'replied_by');
    }
}
