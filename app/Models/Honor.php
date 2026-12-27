<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One line of the loyalty and encouragement register (سجلّ الوفاء والتحفيز) */
class Honor extends Model
{
    public const KINDS = ['loyalty', 'motivation'];

    protected $fillable = ['kind', 'is_member', 'member_id', 'name', 'contribution', 'appreciation', 'honored_on', 'created_by'];

    protected $casts = ['is_member' => 'boolean', 'honored_on' => 'date:Y-m-d'];

    /** The member honoured (null: from outside, or deleted since) */
    public function member()
    {
        return $this->belongsTo(User::class, 'member_id');
    }
}
