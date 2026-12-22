<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** «الإشهارات»: audiovisual (a contract) or newspaper (a picture, what was paid) */
class Advertisement extends Model
{
    public const TYPES = ['audiovisual', 'newspaper'];

    protected $fillable = ['type', 'name', 'legal_rep', 'address', 'phone', 'email', 'contract_end', 'price', 'paid', 'image', 'created_by'];

    protected $casts = [
        'contract_end' => 'date',
        'price' => 'float',
        'paid' => 'float',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
