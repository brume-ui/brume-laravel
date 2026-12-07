<?php

use Brume\Models\Role;
use Brume\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomRoleStub extends Role {}

function permissionColumnsMigration(): object
{
    return require dirname(__DIR__, 3).'/database/migrations/2026_12_07_000001_add_permission_columns_to_brume_users_table.php';
}

it('marks every existing user as super when the columns are added', function () {
    $migration = permissionColumnsMigration();
    $migration->down();

    foreach (['a', 'b'] as $username) {
        DB::table('brume_users')->insert(['username' => $username, 'password' => 'x', 'name' => $username]);
    }

    $migration->up();

    expect(User::query()->where('is_super', true)->count())->toBe(2)
        ->and(User::query()->whereNotNull('disabled_at')->count())->toBe(0);
});

it('creates users non-super and enabled by default', function () {
    $user = brumeUser(super: false);

    expect($user->isSuper())->toBeFalse()
        ->and($user->isDisabled())->toBeFalse();
    expect(brumeUser(['username' => 'root'])->isSuper())->toBeTrue();
});

it('reports a disabled user', function () {
    $user = brumeUser(['disabled_at' => now()]);

    expect($user->fresh()->isDisabled())->toBeTrue()
        ->and($user->fresh()->disabled_at)->toBeInstanceOf(DateTimeInterface::class);
});

it('has the role tables', function () {
    expect(Schema::hasTable('brume_roles'))->toBeTrue()
        ->and(Schema::hasColumns('brume_role_user', ['role_id', 'user_id']))->toBeTrue()
        ->and(Schema::hasColumns('brume_role_permissions', ['role_id', 'permission']))->toBeTrue();
});

it('links users and roles both ways', function () {
    $user = brumeUser(super: false);
    $role = Role::query()->create(['name' => '編輯', 'slug' => 'editor']);

    $user->roles()->attach($role);

    expect($user->roles()->pluck('slug')->all())->toBe(['editor'])
        ->and($role->users()->pluck('username')->all())->toBe(['admin']);
});

it('keeps slugs unique', function () {
    Role::query()->create(['name' => 'A', 'slug' => 'same']);

    expect(fn () => Role::query()->create(['name' => 'B', 'slug' => 'same']))
        ->toThrow(QueryException::class);
});

it('syncs permissions, dropping duplicates and replacing the previous set', function () {
    $role = Role::query()->create(['name' => '編輯', 'slug' => 'editor']);

    $role->syncPermissions(['orders.view', 'orders.update', 'orders.view']);
    expect($role->permissions())->toBe(['orders.update', 'orders.view']);

    $role->syncPermissions(['orders.view']);
    expect($role->permissions())->toBe(['orders.view']);

    $role->syncPermissions([]);
    expect($role->permissions())->toBe([]);
});

it('cascades pivots and permissions when a role is deleted', function () {
    $user = brumeUser(super: false);
    $role = Role::query()->create(['name' => '編輯', 'slug' => 'editor']);
    $user->roles()->attach($role);
    $role->syncPermissions(['orders.view']);

    // SQLite enforces foreign keys only when asked; MySQL always does (the Role model's deleting hook cleans up either way).
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA foreign_keys = ON');
    }
    $role->delete();

    expect(DB::table('brume_role_user')->count())->toBe(0)
        ->and(DB::table('brume_role_permissions')->count())->toBe(0)
        ->and(User::query()->count())->toBe(1);
});

it('uses the configured role model', function () {
    config(['brume.auth.role_model' => CustomRoleStub::class]);

    expect(brumeUser()->roles()->getRelated())->toBeInstanceOf(CustomRoleStub::class);
});
