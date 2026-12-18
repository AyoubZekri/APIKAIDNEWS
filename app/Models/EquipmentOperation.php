<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Equipment handed to a member on a date: its items are its movements */
class EquipmentOperation extends Model
{
    protected $table = 'equipment_operations';

    protected $fillable = ['member_id', 'operation_date', 'added_by'];

    protected $casts = ['operation_date' => 'date:Y-m-d'];

    public function member()
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    public function addedBy()
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function movements()
    {
        return $this->hasMany(EquipmentMovement::class, 'operation_id');
    }
}
