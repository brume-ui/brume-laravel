<?php

use Brume\BrumeServiceProvider;
use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Models\Role;
use Brume\Models\User;
use Brume\Support\Menu;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    // A catalog with orders.* (and a few more) next to the package's brume.users / brume.roles.
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
});

function raPage(string $uri): array
{
    return test()->get($uri)->assertOk()->viewData('page')['props']['envelope']['page'];
}

/** @return array<string, array<string, mixed>> */
function raFields(array $nodes): array
{
    $fields = [];
    $walk = function (array $node) use (&$walk, &$fields) {
        if (($node['type'] ?? null) === 'field' && isset($node['field']['name'])) {
            $fields[$node['field']['name']] = $node['field'];

            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $walk($child);
            }
        }
    };
    $walk($nodes);

    return $fields;
}

/** @param list<string> $permissions */
function raRole(string $name, string $slug, array $permissions = [], int $members = 0): Role
{
    $role = Role::query()->forceCreate(['name' => $name, 'slug' => $slug]);
    $role->syncPermissions($permissions);
    for ($i = 0; $i < $members; $i++) {
        brumeUser(['username' => "{$slug}-member-{$i}"], super: false)->roles()->attach($role->id);
    }

    return $role;
}

it('registers the role page under brume.auth.roles.* with the reserved brume.roles key', function () {
    app()->setLocale('zh_TW');
    expect(Route::has('brume.auth.roles.index'))->toBeTrue()
        ->and(route('brume.auth.roles.index', absolute: false))->toBe('/admin/auth/roles')
        ->and(Route::getRoutes()->getByName('brume.auth.roles.update')->gatherMiddleware())->toContain('brume.auth', 'brume.authorize')
        ->and(Brume::permissions()->resource('brume.roles')['label'])->toBe('角色');

    $this->actingAs(brumeUserWith(['brume.users.view']), 'brume');
    $this->get('/admin/auth/roles')->assertForbidden();
});

it('lists name, slug, member count and the count of permissions the catalog still has', function () {
    $this->actingAs(brumeUser(), 'brume');
    $support = raRole('客服', 'support', ['orders.view', 'orders.update', 'retired.view'], members: 2);

    $list = raPage('/admin/auth/roles');
    $row = array_column($list['rows'], null, 'id')[$support->id];

    expect(array_column($list['columns'], 'label'))->toBe(['名稱', '代碼', '人數', '權限數'])
        ->and($row['name'])->toBe('客服')
        ->and($row['slug'])->toBe('support')
        ->and($row['users_count'])->toBe(2)
        ->and($row['permissions_count'])->toBe(2);
});

it('creates a role with name, slug and permissions, and validates the slug', function () {
    $this->actingAs(brumeUser(), 'brume');

    $this->postJson('/admin/auth/roles', ['values' => ['name' => '倉管', 'slug' => 'stock', 'permissions' => ['orders.view', 'brume.users.view']]])->assertOk();
    $role = Role::query()->where('slug', 'stock')->firstOrFail();
    expect($role->name)->toBe('倉管')->and($role->permissions())->toBe(['brume.users.view', 'orders.view']);

    $this->postJson('/admin/auth/roles', ['values' => ['name' => '重複', 'slug' => 'stock', 'permissions' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors('slug');
    $this->postJson('/admin/auth/roles', ['values' => ['name' => '大寫', 'slug' => 'Not A Slug', 'permissions' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors('slug');
    $this->postJson('/admin/auth/roles', ['values' => ['name' => '', 'slug' => 'nameless', 'permissions' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
});

it('emits the permissions field with the catalog, valid against v0.json', function () {
    $this->actingAs(brumeUser(), 'brume');
    $role = raRole('客服', 'support', ['orders.view']);

    $edit = $this->getJson("/admin/auth/roles/{$role->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json();
    $fields = raFields($edit['page']['form']['nodes']);
    $resources = array_column($fields['permissions']['catalog']['resources'], null, 'key');

    expect(array_map(fn ($f) => $f['label'], $fields))->toBe(['name' => '名稱', 'slug' => '代碼', 'permissions' => '權限'])
        ->and($fields['permissions']['type'])->toBe('permissions')
        ->and($fields['permissions']['catalog'])->toBe(Brume::permissions()->toArray())
        ->and($resources['brume.users']['label'])->toBe('管理員')
        ->and($resources['brume.roles']['label'])->toBe('角色')
        ->and($edit['page']['values']['permissions'])->toBe(['orders.view'])
        ->and(JsonSchema::errors($edit, 'PageEnvelope'))->toBe([]);
});

it('deletes a role in use after a confirm that names its member count; members simply lose it (Review Focus 6)', function () {
    $this->actingAs(brumeUser(), 'brume');
    $busy = raRole('客服', 'support', ['orders.view'], members: 3);
    $idle = raRole('閒置', 'idle', ['orders.view']);

    $list = raPage('/admin/auth/roles');
    $rows = array_column($list['rows'], null, 'id');
    $defs = array_column($list['actions']['row'], null, 'key');

    [$busyKey] = $rows[$busy->id]['_meta']['actions'];
    [$idleKey] = $rows[$idle->id]['_meta']['actions'];
    expect($defs[$busyKey]['confirm']['description'])->toContain('3 位管理員')
        ->and($defs[$busyKey]['label'])->toBe('刪除')
        ->and($defs[$idleKey]['confirm']['description'])->toContain('沒有管理員')
        ->and(array_column($list['actions']['batch'], 'key'))->toBe(['delete']);

    $members = $busy->users()->pluck('brume_users.id')->all();
    $this->postJson("/admin/auth/roles/_brume/actions/{$busyKey}", ['target' => 'row', 'ids' => [$busy->id]])->assertOk();

    expect(Role::query()->find($busy->id))->toBeNull()
        ->and(DB::table('brume_role_user')->where('role_id', $busy->id)->count())->toBe(0)
        ->and(DB::table('brume_role_permissions')->where('role_id', $busy->id)->count())->toBe(0)
        ->and(User::query()->whereKey($members)->count())->toBe(3);

    // A role without members is deleted the same way; so is a batch.
    $this->postJson("/admin/auth/roles/_brume/actions/{$idleKey}", ['target' => 'row', 'ids' => [$idle->id]])->assertOk();
    expect(Role::query()->find($idle->id))->toBeNull();
});

it('deletes the selected roles in a batch', function () {
    $this->actingAs(brumeUser(), 'brume');
    $a = raRole('甲', 'role-a', members: 1);
    $b = raRole('乙', 'role-b');

    $this->postJson('/admin/auth/roles/_brume/actions/delete', ['target' => 'batch', 'ids' => [$a->id, $b->id]])->assertOk();
    expect(Role::query()->whereKey([$a->id, $b->id])->count())->toBe(0);
});

it('needs brume.roles.delete to delete a role', function () {
    $role = raRole('客服', 'support');
    $this->actingAs(brumeUserWith(['brume.roles.view', 'brume.roles.update']), 'brume');

    $list = raPage('/admin/auth/roles');
    expect($list['actions']['row'])->toBe([])
        ->and($list['actions']['batch'])->toBe([]);
    $this->postJson('/admin/auth/roles/_brume/actions/delete', ['target' => 'row', 'ids' => [$role->id]])->assertForbidden();
    expect(Role::query()->find($role->id))->not->toBeNull();
});

it('adds a 系統管理 group with 管理員 and 角色 to the default menu', function () {
    app()->setLocale('zh_TW');
    $menu = (require dirname(__DIR__, 3).'/config/brume.php')['menu'];
    $items = (new Menu($menu))->items();
    $system = collect($items)->firstWhere('title', '系統管理');

    expect($system)->not->toBeNull()
        ->and($system['children'])->toBe([
            ['title' => '管理員', 'icon' => 'users', 'url' => '/admin/auth/users'],
            ['title' => '角色', 'icon' => 'shield', 'url' => '/admin/auth/roles'],
            ['title' => '選單', 'icon' => 'list-tree', 'url' => '/admin/auth/menu'],
            ['title' => '操作紀錄', 'icon' => 'history', 'url' => '/admin/auth/logs'],
            ['title' => '設定', 'icon' => 'sliders-horizontal', 'url' => '/admin/auth/settings'],
        ]);

    app()->setLocale('en');
    expect(collect((new Menu($menu))->items())->pluck('title')->all())->toContain('System');
});

it('has every new key in en, zh_TW and zh_CN', function () {
    $keys = function (string $locale, string $file): array {
        $flatten = function (array $lines, string $prefix = '') use (&$flatten): array {
            $out = [];
            foreach ($lines as $key => $value) {
                $out = [...$out, ...(is_array($value) ? $flatten($value, "{$prefix}{$key}.") : ["{$prefix}{$key}"])];
            }

            return $out;
        };

        return $flatten(require dirname(__DIR__, 3)."/lang/{$locale}/{$file}.php");
    };

    foreach (['en', 'zh_TW', 'zh_CN'] as $locale) {
        expect($keys($locale, 'validation'))->toContain('permission_names');
    }
    foreach (['admin', 'menu'] as $file) {
        $zhTw = $keys('zh_TW', $file);
        sort($zhTw);
        foreach (['en', 'zh_CN'] as $locale) {
            $other = $keys($locale, $file);
            sort($other);
            expect($other)->toBe($zhTw, "{$locale}/{$file}.php");
        }
    }
});

it('emits Form::permissions() as a permissions field with catalog and locked, valid against v0.json', function () {
    $form = Form::make(Role::class)->submitTo('post', '/admin/roles');
    $form->permissions('permissions', '權限')
        ->catalog(['resources' => [['key' => 'orders', 'label' => '訂單', 'abilities' => [['key' => 'view'], ['key' => 'refund', 'label' => '退款']]]]])
        ->editableNames(['orders.view']);

    $page = $form->toSchema(Request::create('/'));
    $field = raFields($page['form']['nodes'])['permissions'];

    expect($field['type'])->toBe('permissions')
        ->and($field['catalog']['resources'][0]['key'])->toBe('orders')
        ->and($field['locked'])->toBe(['orders.refund'])
        ->and($page['values']['permissions'])->toBe([])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope'))->toBe([]);
});

it('falls back to Brume\Models\Role when a published auth config has no role_model', function () {
    // brume:install publishes config/brume.php; mergeConfigFrom() only merges top-level keys, so an
    // upgraded project's `auth` array lacks role_model.
    config(['brume.auth' => ['guard' => 'brume', 'model' => User::class, 'table' => 'brume_users']]);
    $role = raRole('客服', 'support', ['orders.view']);
    $member = brumeUser(['username' => 'member'], super: false);
    $member->roles()->attach($role->id);

    $this->actingAs(brumeUser(), 'brume');
    $this->get('/admin/auth/users')->assertOk();
    $this->get('/admin/auth/users/create')->assertOk();
    $this->get("/admin/auth/users/{$member->id}/edit")->assertOk();
    $this->get('/admin/auth/roles')->assertOk();
    $this->get("/admin/auth/roles/{$role->id}/edit")->assertOk();

    $this->actingAs(brumeUserWith(['orders.view', 'brume.roles.view', 'brume.roles.update', 'brume.users.view', 'brume.users.update']), 'brume');
    $this->get('/admin/auth/roles')->assertOk();
    $this->get("/admin/auth/users/{$member->id}/edit")->assertOk();

    expect(Role::modelClass())->toBe(Role::class);
});

it('uses role_model when the config names one', function () {
    config(['brume.auth.role_model' => RoleAdminCustomRole::class]);

    expect(Role::modelClass())->toBe(RoleAdminCustomRole::class);
});

class RoleAdminCustomRole extends Role {}
