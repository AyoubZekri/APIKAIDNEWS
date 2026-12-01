<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $fillable = ['name', 'type', 'permissions', 'section_id'];

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
