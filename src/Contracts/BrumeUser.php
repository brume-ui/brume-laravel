<?php

namespace Brume\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * The account model behind `brume.auth.model` (spec §6.2): Brume reads accounts only through these
 * methods. `use Brume\Models\Concerns\BrumeAccount;` gives the defaults; a table shared with
 * customers overrides canAccessBrume() and scopeBrumeAccounts().
 */
interface BrumeUser
{
    public function isSuper(): bool;

    /** Whether the account was disabled on the 管理員 page (`disabled_at` set). */
    public function isDisabled(): bool;

    public function roles(): BelongsToMany;

    /** Whether this account may sign in to the admin at all; checked at login and on every request. */
    public function canAccessBrume(): bool;

    /** The accounts the 管理員 page lists. */
    public function scopeBrumeAccounts(Builder $query): void;

    /** The value the account signs in with (the `brume.auth.username` column). */
    public function brumeLogin(): string;

    public function brumeDisplayName(): string;

    public function brumeAvatarUrl(): ?string;
}
