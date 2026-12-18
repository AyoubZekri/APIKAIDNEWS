<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One item of an operation: «تسليم» while the member has it, «إرجاع» once given back */
class EquipmentMovement extends Model
{
    public const HANDED = 'تسليم';
    public const RETURNED = 'إرجاع';

    protected $table = 'equipment_movements';

    public $timestamps = false;

    protected $fillable = ['operation_id', 'equipment_id', 'quantity', 'movement_status', 'delivery_date', 'delivery_condition', 'return_date', 'return_condition'];

    protected $casts = ['quantity' => 'integer', 'delivery_date' => 'date:Y-m-d', 'return_date' => 'date:Y-m-d'];

    public function operation()
    {
        return $this->belongsTo(EquipmentOperation::class, 'operation_id');
    }

    public function equipment()
    {
        return $this->belongsTo(Equipment::class, 'equipment_id');
    }
}
