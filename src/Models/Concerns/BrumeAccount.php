<?php

namespace Brume\Models\Concerns;

use Brume\Models\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The default Brume\Contracts\BrumeUser (spec §6.2, §6.2a) for an Eloquent account model: `is_super`
 * and `disabled_at` columns, every account may enter, the login read from the `brume.auth.username`
 * column, the display name from `name` and the avatar from `avatar` when the row has them.
 */
trait BrumeAccount
{
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::modelClass(), 'brume_role_user', 'user_id', 'role_id');
    }

    public function isSuper(): bool
    {
        return (bool) $this->getAttribute('is_super');
    }

    public function isDisabled(): bool
    {
        return $this->getAttribute('disabled_at') !== null;
    }

    public function canAccessBrume(): bool
    {
        return true;
    }

    public function scopeBrumeAccounts(Builder $query): void {}

    public function brumeLogin(): string
    {
        return (string) $this->brumeAccountAttribute((string) config('brume.auth.username', 'username'));
    }

    public function brumeDisplayName(): string
    {
        $name = $this->brumeAccountAttribute('name');

        return filled($name) ? (string) $name : $this->brumeLogin();
    }

    public function brumeAvatarUrl(): ?string
    {
        $avatar = $this->brumeAccountAttribute('avatar');

        return filled($avatar) ? (string) $avatar : null;
    }

    /** A column's value, or null when the row has no such column (safe under Model::preventAccessingMissingAttributes()). */
    private function brumeAccountAttribute(string $key): mixed
    {
        return array_key_exists($key, $this->getAttributes()) ? $this->getAttribute($key) : null;
    }
}
