<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One kind of equipment (OEO's «العتاد»): how many in all, how many in store, its picture */
class Equipment extends Model
{
    protected $table = 'equipments';

    protected $fillable = ['name', 'total_quantity', 'available_quantity', 'image', 'added_by'];

    protected $casts = ['total_quantity' => 'integer', 'available_quantity' => 'integer'];

    public function movements()
    {
        return $this->hasMany(EquipmentMovement::class, 'equipment_id');
    }
}
