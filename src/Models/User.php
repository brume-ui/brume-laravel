<?php

namespace Brume\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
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

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(config('brume.auth.role_model', Role::class), 'brume_role_user', 'user_id', 'role_id');
    }

    public function isSuper(): bool
    {
        return (bool) $this->is_super;
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }
}
