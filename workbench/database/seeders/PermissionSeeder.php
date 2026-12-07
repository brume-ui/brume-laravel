<?php

namespace Workbench\Database\Seeders;

use Brume\Models\Role;
use Brume\Models\User;
use Illuminate\Database\Seeder;

/**
 * Two demo roles and one account each (password as the other demo accounts: `admin1234`), so the
 * permission demo and its e2e have a user who can only refund orders and one who can only ship
 * products. Idempotent, so the e2e suite can run it again to put the roles back.
 */
class PermissionSeeder extends Seeder
{
    /** @var array<string, array{name: string, account: string, permissions: list<string>}> */
    public const ROLES = [
        'support' => [
            'name' => '客服',
            'account' => '客服人員',
            // Grid 示範 stands in for a members page: the workbench has no member resource.
            'permissions' => ['orders.view', 'orders.refund', 'grid-showcase.view'],
        ],
        'warehouse' => [
            'name' => '倉管',
            'account' => '倉管人員',
            'permissions' => ['products.view', 'products.update', 'products.ship'],
        ],
    ];

    public function run(): void
    {
        foreach (self::ROLES as $username => $demo) {
            $role = Role::query()->updateOrCreate(['slug' => $username], ['name' => $demo['name']]);
            $role->syncPermissions($demo['permissions']);

            $user = User::query()->where('username', $username)->first() ?? new User(['username' => $username]);
            $user->forceFill([
                'name' => $demo['account'],
                'password' => 'admin1234',
                'is_super' => false,
                'disabled_at' => null,
            ])->save();
            $user->roles()->sync([$role->getKey()]);
        }
    }
}
