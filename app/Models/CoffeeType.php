<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A kind of coffee sold («النقل والقهوة») and its price */
class CoffeeType extends Model
{
    protected $fillable = ['name', 'price'];

    protected $casts = ['price' => 'float'];
}
