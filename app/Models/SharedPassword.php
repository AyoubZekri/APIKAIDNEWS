<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One of the team's shared accounts: its password is stored encrypted, and never sent with the list */
class SharedPassword extends Model
{
    protected $fillable = ['title', 'username', 'password', 'url', 'note', 'created_by', 'updated_by'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return ['password' => 'encrypted'];
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
