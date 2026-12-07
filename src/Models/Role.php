<?php

namespace Brume\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

class Role extends Model
{
    protected $table = 'brume_roles';

    protected $fillable = ['name', 'slug'];

    /**
     * The role model class: `brume.auth.role_model`, or this class when the config has none (a
     * config/brume.php published before roles existed keeps its own `auth` array, and
     * mergeConfigFrom() only merges top-level keys).
     *
     * @return class-string<Role>
     */
    public static function modelClass(): string
    {
        return config('brume.auth.role_model') ?: self::class;
    }

    /** Members simply lose a deleted role, whether or not the connection enforces the foreign keys. */
    protected static function booted(): void
    {
        static::deleting(function (Role $role) {
            $role->getConnection()->table('brume_role_user')->where('role_id', $role->getKey())->delete();
            $role->getConnection()->table('brume_role_permissions')->where('role_id', $role->getKey())->delete();
        });
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(config('brume.auth.model', User::class), 'brume_role_user', 'role_id', 'user_id');
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return DB::table('brume_role_permissions')
            ->where('role_id', $this->getKey())
            ->orderBy('permission')
            ->pluck('permission')
            ->all();
    }

    /** @param list<string> $names */
    public function syncPermissions(array $names): void
    {
        $names = array_values(array_unique($names));

        DB::transaction(function () use ($names) {
            DB::table('brume_role_permissions')->where('role_id', $this->getKey())->delete();

            if ($names !== []) {
                DB::table('brume_role_permissions')->insert(array_map(
                    fn (string $name) => ['role_id' => $this->getKey(), 'permission' => $name],
                    $names,
                ));
            }
        });
    }
}
