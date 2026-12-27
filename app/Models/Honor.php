<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the loyalty and encouragement register (سجلّ الوفاء والتحفيز) */
class Honor extends Model
{
    public const KINDS = ['loyalty', 'motivation'];

    protected $fillable = ['kind', 'is_member', 'member_id', 'name', 'contribution', 'appreciation', 'created_by'];

    protected $casts = ['is_member' => 'boolean'];

    /** The member honoured (null: from outside, or deleted since) */
    public function member()
    {
        return $this->belongsTo(User::class, 'member_id');
    }
}
