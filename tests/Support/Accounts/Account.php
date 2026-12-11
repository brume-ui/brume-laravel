<?php

namespace Brume\Tests\Support\Accounts;

use Brume\Contracts\BrumeUser;
use Brume\Models\Concerns\BrumeAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A project's own accounts table shared by staff and customers (spec §6.2): staff sign in with their
 * email, customers never reach the admin. No avatar column. Table in tests/database/migrations.
 *
 * @property int $id
 * @property string $email
 * @property string $name
 * @property bool $is_staff
 * @property bool $is_super
 */
class Account extends Authenticatable implements BrumeUser
{
    use BrumeAccount;

    protected $table = 'accounts';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_staff' => 'boolean',
            'is_super' => 'boolean',
            'disabled_at' => 'datetime',
        ];
    }

    public function canAccessBrume(): bool
    {
        return $this->is_staff;
    }

    public function scopeBrumeAccounts(Builder $query): void
    {
        $query->where('is_staff', true);
    }
}
