<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One of a member's other documents: its name and its file (in storage, «documents/») */
class MemberDocument extends Model
{
    protected $fillable = ['user_id', 'name', 'file'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
