<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One operation of «النقل والقهوة»: a member's transport paid, or coffee sold to a member */
class TransportCoffeeOp extends Model
{
    public const TRANSPORT = 'transport';
    public const COFFEE = 'coffee';

    protected $fillable = [
        'kind', 'member_id', 'amount', 'paid', 'coffee_type_id', 'coffee_name', 'unit_price', 'quantity', 'items', 'fund_id',
        'payment_expense_id', 'fund_transaction_id', 'op_date', 'created_by',
    ];

    protected $casts = [
        'amount' => 'float',
        'paid' => 'float',
        'unit_price' => 'float',
        'quantity' => 'integer',
        'items' => 'array',
        'op_date' => 'date:Y-m-d',
    ];

    public function member()
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function fund()
    {
        return $this->belongsTo(Fund::class);
    }
}
