<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One of the team's shared passwords (and what it is for): its password is stored encrypted, and never sent with the list */
class SharedPassword extends Model
{
    protected $fillable = ['title', 'password', 'created_by', 'updated_by'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'encrypted'];
    }
}
