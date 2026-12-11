<?php

namespace Brume\Models;

use Brume\Contracts\BrumeUser;
use Brume\Models\Concerns\BrumeAccount;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements BrumeUser
{
    use BrumeAccount;

    protected $fillable = ['username', 'password', 'name', 'avatar'];

    protected $hidden = ['password', 'remember_token'];

    public function getTable(): string
    {
        return config('brume.auth.table', 'brume_users');
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_super' => 'boolean',
            'disabled_at' => 'datetime',
        ];
    }
}
