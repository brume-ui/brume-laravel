<?php

use Brume\BrumeServiceProvider;
use Brume\Models\Role;
use Brume\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

beforeEach(function () {
    // A catalog with orders.* (and a few more) next to the package's brume.users / brume.roles.
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
});

const ESC_USER_ADMIN = ['brume.users.view', 'brume.users.create', 'brume.users.update', 'orders.view', 'orders.update'];

const ESC_ROLE_ADMIN = ['brume.roles.view', 'brume.roles.create', 'brume.roles.update', 'brume.roles.delete', 'orders.view', 'orders.update'];

function escPage(string $uri): array
{
    return test()->get($uri)->assertOk()->viewData('page')['props']['envelope']['page'];
}

/** @return array<string, array<string, mixed>> */
function escFields(array $nodes): array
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
function escRole(string $name, array $permissions): Role
{
    $role = Role::query()->forceCreate(['name' => $name, 'slug' => Str::slug($name) ?: 'role-'.Str::random(6)]);
    $role->syncPermissions($permissions);

    return $role;
}

// ---------------------------------------------------------------- 管理員

it('gives a non-super editor no edit link and no disable/enable on super rows', function () {
    $editor = brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']);
    $boss = brumeUser(['username' => 'boss']);
    $retired = brumeUser(['username' => 'retired', 'disabled_at' => now()]);
    $amy = brumeUser(['username' => 'amy'], super: false);
    $this->actingAs($editor, 'brume');

    $list = escPage('/admin/auth/users');
    $rows = array_column($list['rows'], null, 'id');

    // The {id} template would give every row an edit entry, so a non-super editor gets per-row links only.
    expect($list['resource'])->not->toHaveKey('editUrl')
        ->and($rows[$boss->id]['_meta'] ?? [])->not->toHaveKey('editUrl')
        ->and($rows[$boss->id]['_meta']['actions'])->toBe([])
        ->and($rows[$retired->id]['_meta']['actions'])->toBe([])
        ->and($rows[$amy->id]['_meta']['editUrl'])->toBe("/admin/auth/users/{$amy->id}/edit")
        ->and($rows[$amy->id]['_meta']['actions'])->toBe(['disable']);
});

it('answers 403 to a non-super editor who edits, saves or disables a super admin directly', function () {
    $editor = brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']);
    $boss = brumeUser(['username' => 'boss', 'password' => 'boss-original']);
    $retired = brumeUser(['username' => 'retired', 'disabled_at' => now()]);
    $this->actingAs($editor, 'brume');

    $this->get("/admin/auth/users/{$boss->id}/edit")->assertForbidden();
    $this->getJson("/admin/auth/users/{$boss->id}/edit", ['X-Brume-Form' => '1'])->assertForbidden();
    $this->getJson("/admin/auth/users/{$boss->id}/_brume/form-options?field=roles", ['X-Brume-Form' => '1'])->assertForbidden();
    $this->putJson("/admin/auth/users/{$boss->id}", ['values' => ['username' => 'boss', 'name' => '被改', 'password' => 'hijacked-pass', 'roles' => []]])->assertForbidden();
    $this->postJson('/admin/auth/users/_brume/actions/disable', ['target' => 'row', 'ids' => [$boss->id]])->assertForbidden();
    $this->postJson('/admin/auth/users/_brume/actions/enable', ['target' => 'row', 'ids' => [$retired->id]])->assertForbidden();

    $boss->refresh();
    expect($boss->name)->toBe('管理員')
        ->and(Hash::check('boss-original', $boss->password))->toBeTrue()
        ->and($boss->isDisabled())->toBeFalse()
        ->and($retired->fresh()->isDisabled())->toBeTrue();
});

it('shows the super switch to super admins only and ignores a forged one', function () {
    $editor = brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']);
    $amy = brumeUser(['username' => 'amy'], super: false);
    $this->actingAs($editor, 'brume');

    $fields = escFields($this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->assertOk()->json('page.form.nodes'));
    expect($fields)->not->toHaveKey('is_super')->and($fields)->toHaveKeys(['username', 'name', 'avatar', 'password', 'roles']);

    $this->postJson('/admin/auth/users', ['values' => ['username' => 'mallory', 'name' => '偷渡', 'password' => 'mallory-pass', 'is_super' => true]])->assertOk();
    expect(User::query()->where('username', 'mallory')->firstOrFail()->isSuper())->toBeFalse();

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy', 'password' => '', 'roles' => [], 'is_super' => true]])->assertOk();
    expect($amy->fresh()->isSuper())->toBeFalse();

    // Their own row too: no switch, no way to make themselves super.
    $this->putJson("/admin/auth/users/{$editor->id}", ['values' => ['username' => 'editor', 'name' => 'Me', 'password' => '', 'is_super' => true]])->assertOk();
    expect($editor->fresh()->isSuper())->toBeFalse();
});

it('offers a non-super editor only roles whose permissions they all hold, and 422s a forged role', function () {
    $editor = brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']);
    $within = escRole('訂單檢視', ['orders.view']);
    $empty = escRole('空角色', []);
    $beyond = escRole('訂單刪除', ['orders.view', 'orders.delete']);
    $amy = brumeUser(['username' => 'amy'], super: false);
    $this->actingAs($editor, 'brume');

    $roles = escFields($this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->json('page.form.nodes'))['roles'];
    $offered = array_column($roles['options'], 'value');
    expect($offered)->toContain((string) $within->id, (string) $empty->id)
        ->and($offered)->not->toContain((string) $beyond->id);

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy', 'password' => '', 'roles' => [(string) $beyond->id]]])
        ->assertUnprocessable()->assertJsonValidationErrors('roles.0');
    expect($amy->roles()->count())->toBe(0);

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy', 'password' => '', 'roles' => [(string) $within->id]]])->assertOk();
    expect($amy->roles()->pluck('brume_roles.id')->all())->toBe([$within->id]);
});

it('leaves an admin holding a role the non-super editor may not assign out of their reach (R7)', function () {
    // A role the editor cannot assign grants something they lack, so its holder is broader than the
    // editor: no edit at all, and the roles stay as they are.
    $editor = brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']);
    $within = escRole('訂單檢視', ['orders.view']);
    $beyond = escRole('訂單刪除', ['orders.view', 'orders.delete']);
    $amy = brumeUser(['username' => 'amy'], super: false);
    $amy->roles()->attach($beyond->id);
    $this->actingAs($editor, 'brume');

    $this->getJson("/admin/auth/users/{$amy->id}/edit", ['X-Brume-Form' => '1'])->assertForbidden();
    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy', 'password' => '', 'roles' => [(string) $within->id]]])->assertForbidden();
    expect($amy->roles()->pluck('brume_roles.id')->all())->toBe([$beyond->id]);
});

it('lets a super admin assign any role', function () {
    $this->actingAs(brumeUser(), 'brume');
    $beyond = escRole('全部', ['orders.view', 'orders.delete', 'brume.roles.update']);
    $amy = brumeUser(['username' => 'amy'], super: false);

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy', 'password' => '', 'roles' => [(string) $beyond->id]]])->assertOk();
    expect($amy->roles()->pluck('brume_roles.id')->all())->toBe([$beyond->id]);
});

// ---------------------------------------------------------------- 角色

it('locks the catalog names a non-super editor lacks in the matrix, and none for a super admin', function () {
    $editor = brumeUserWith(ESC_ROLE_ADMIN, ['username' => 'editor']);
    $this->actingAs($editor, 'brume');

    $field = escFields($this->getJson('/admin/auth/roles/create', ['X-Brume-Form' => '1'])->assertOk()->json('page.form.nodes'))['permissions'];
    $all = collect($field['catalog']['resources'])->flatMap(fn ($r) => array_map(fn ($a) => $r['key'].'.'.$a['key'], $r['abilities']))->all();

    expect($field['type'])->toBe('permissions')
        ->and($field['locked'])->toEqualCanonicalizing(array_values(array_diff($all, ESC_ROLE_ADMIN)))
        ->and($field['locked'])->not->toContain('orders.view', 'brume.roles.update');

    $this->actingAs(brumeUser(['username' => 'boss']), 'brume');
    $field = escFields($this->getJson('/admin/auth/roles/create', ['X-Brume-Form' => '1'])->json('page.form.nodes'))['permissions'];
    expect($field)->not->toHaveKey('locked');
});

it('keeps permissions the editor lacks, applies their own ticks and ignores a forged name (Review Focus 4)', function () {
    $editor = brumeUserWith(ESC_ROLE_ADMIN, ['username' => 'editor']);
    $role = escRole('客服', ['orders.view', 'orders.update', 'orders.delete', 'orders.export']);
    $this->actingAs($editor, 'brume');

    // Unticks orders.update (theirs), sends orders.delete off (not theirs: kept) and forges orders.refund and brume.users.update (not theirs: ignored).
    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => [
        'name' => '客服', 'slug' => 'support-desk', 'permissions' => ['orders.view', 'orders.refund', 'brume.users.update'],
    ]])->assertOk();

    expect($role->fresh()->permissions())->toBe(['orders.delete', 'orders.export', 'orders.view']);

    // Ticking one of their own applies.
    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => [
        'name' => '客服', 'slug' => 'support-desk', 'permissions' => ['orders.view', 'orders.update'],
    ]])->assertOk();
    expect($role->fresh()->permissions())->toBe(['orders.delete', 'orders.export', 'orders.update', 'orders.view']);
});

it('creates a role with only the names the non-super editor holds', function () {
    $this->actingAs(brumeUserWith(ESC_ROLE_ADMIN, ['username' => 'editor']), 'brume');

    $this->postJson('/admin/auth/roles', ['values' => [
        'name' => '新角色', 'slug' => 'fresh', 'permissions' => ['orders.view', 'orders.delete', 'brume.users.update'],
    ]])->assertOk();

    expect(Role::query()->where('slug', 'fresh')->firstOrFail()->permissions())->toBe(['orders.view']);
});

it('hides stale names, drops them on the next save and 422s a malformed name (Review Focus 5)', function () {
    $this->actingAs(brumeUser(), 'brume');
    $role = escRole('客服', ['orders.view', 'orders.gone', 'retired.view']);

    $page = $this->getJson("/admin/auth/roles/{$role->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json('page');
    expect($page['values']['permissions'])->toBe(['orders.view']);

    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => ['name' => '客服', 'slug' => 'support', 'permissions' => ['orders.view', 'Orders.View']]])
        ->assertUnprocessable()->assertJsonValidationErrors('permissions');
    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => ['name' => '客服', 'slug' => 'support', 'permissions' => ['orders.view', 42]]])
        ->assertUnprocessable()->assertJsonValidationErrors('permissions');
    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => ['name' => '客服', 'slug' => 'support', 'permissions' => 'orders.view']])
        ->assertUnprocessable()->assertJsonValidationErrors('permissions');
    expect($role->fresh()->permissions())->toBe(['orders.gone', 'orders.view', 'retired.view']);

    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => ['name' => '客服', 'slug' => 'support', 'permissions' => ['orders.view', 'orders.update']]])->assertOk();
    expect($role->fresh()->permissions())->toBe(['orders.update', 'orders.view']);
});

it('answers 403 to a non-super editor who edits a role they belong to', function () {
    $editor = brumeUserWith(ESC_ROLE_ADMIN, ['username' => 'editor']);
    $own = $editor->roles()->firstOrFail();
    $other = escRole('倉管', ['orders.view']);
    $this->actingAs($editor, 'brume');

    $rows = array_column(escPage('/admin/auth/roles')['rows'], null, 'id');
    expect($rows[$own->id]['_meta'] ?? [])->not->toHaveKey('editUrl')
        ->and($rows[$other->id]['_meta']['editUrl'])->toBe("/admin/auth/roles/{$other->id}/edit");

    $this->get("/admin/auth/roles/{$own->id}/edit")->assertForbidden();
    $this->getJson("/admin/auth/roles/{$own->id}/edit", ['X-Brume-Form' => '1'])->assertForbidden();
    $this->putJson("/admin/auth/roles/{$own->id}", ['values' => [
        'name' => $own->name, 'slug' => $own->slug, 'permissions' => [...ESC_ROLE_ADMIN, 'brume.users.update'],
    ]])->assertForbidden();

    expect($own->fresh()->permissions())->toEqualCanonicalizing(ESC_ROLE_ADMIN);
    $this->getJson("/admin/auth/roles/{$other->id}/edit", ['X-Brume-Form' => '1'])->assertOk();
});

it('lets a super admin edit a role they belong to', function () {
    $boss = brumeUser();
    $role = escRole('主管', ['orders.view']);
    $boss->roles()->attach($role->id);
    $this->actingAs($boss, 'brume');

    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => ['name' => '主管', 'slug' => 'lead', 'permissions' => ['orders.view', 'orders.delete']]])->assertOk();
    expect($role->fresh()->permissions())->toBe(['orders.delete', 'orders.view']);
});

// ---------------------------------------------------------------- Fix round 1 (R7): broader admins

it('refuses a non-super editor any edit of an admin whose roles grant more than the editor has (R7)', function () {
    $editor = brumeUserWith(['brume.users.view', 'brume.users.update', 'orders.view'], ['username' => 'editor']);
    $broad = brumeUser(['username' => 'broad', 'password' => 'broad-original'], super: false);
    $broad->roles()->attach(escRole('全權', ['orders.view', 'orders.update', 'orders.delete', 'brume.roles.update'])->id);
    $this->actingAs($editor, 'brume');

    $rows = array_column(escPage('/admin/auth/users')['rows'], null, 'id');
    expect($rows[$broad->id]['_meta'] ?? [])->not->toHaveKey('editUrl')
        ->and($rows[$broad->id]['_meta']['actions'])->toBe([]);

    $this->get("/admin/auth/users/{$broad->id}/edit")->assertForbidden();
    $this->getJson("/admin/auth/users/{$broad->id}/_brume/form-options?field=roles", ['X-Brume-Form' => '1'])->assertForbidden();
    $this->postJson("/admin/auth/users/{$broad->id}/_brume/upload", [])->assertForbidden();
    $this->putJson("/admin/auth/users/{$broad->id}", ['values' => ['username' => 'broad', 'name' => '被接管', 'password' => 'taken-over-pass', 'roles' => []]])->assertForbidden();
    $this->postJson('/admin/auth/users/_brume/actions/disable', ['target' => 'row', 'ids' => [$broad->id]])->assertForbidden();

    $broad->refresh();
    expect(Hash::check('broad-original', $broad->password))->toBeTrue()
        ->and($broad->name)->toBe('管理員')
        ->and($broad->isDisabled())->toBeFalse()
        ->and($broad->roles()->count())->toBe(1);
});

it('lets a non-super editor edit and disable an admin whose roles grant no more than theirs (R7)', function () {
    $editor = brumeUserWith(['brume.users.view', 'brume.users.update', 'orders.view'], ['username' => 'editor']);
    $narrow = brumeUser(['username' => 'narrow'], super: false);
    $narrow->roles()->attach(escRole('檢視', ['orders.view'])->id);
    $this->actingAs($editor, 'brume');

    $rows = array_column(escPage('/admin/auth/users')['rows'], null, 'id');
    expect($rows[$narrow->id]['_meta']['editUrl'])->toBe("/admin/auth/users/{$narrow->id}/edit")
        ->and($rows[$narrow->id]['_meta']['actions'])->toBe(['disable']);

    $this->putJson("/admin/auth/users/{$narrow->id}", ['values' => ['username' => 'narrow', 'name' => '新名字', 'password' => 'narrow-changed', 'roles' => []]])->assertOk();
    expect(Hash::check('narrow-changed', $narrow->fresh()->password))->toBeTrue();
    $this->postJson('/admin/auth/users/_brume/actions/disable', ['target' => 'row', 'ids' => [$narrow->id]])->assertOk();
    expect($narrow->fresh()->isDisabled())->toBeTrue();
});

it('counts stored names the catalog no longer has when deciding what a non-super editor may assign or edit', function () {
    $editor = brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']);
    $stale = escRole('舊退款', ['orders.view', 'orders.gone']);
    $holder = brumeUser(['username' => 'holder'], super: false);
    $holder->roles()->attach($stale->id);
    $this->actingAs($editor, 'brume');

    $roles = escFields($this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->json('page.form.nodes'))['roles'];
    expect(array_column($roles['options'], 'value'))->not->toContain((string) $stale->id);
    $this->postJson('/admin/auth/users', ['values' => ['username' => 'newbie', 'name' => '新人', 'password' => 'newbie-pass', 'roles' => [(string) $stale->id]]])
        ->assertUnprocessable()->assertJsonValidationErrors('roles.0');
    $this->putJson("/admin/auth/users/{$holder->id}", ['values' => ['username' => 'holder', 'name' => 'H', 'password' => 'holder-pass', 'roles' => []]])->assertForbidden();
});

it('422s a forged role id on store as well as on update', function () {
    $this->actingAs(brumeUserWith(ESC_USER_ADMIN, ['username' => 'editor']), 'brume');
    $beyond = escRole('訂單刪除', ['orders.view', 'orders.delete']);

    $this->postJson('/admin/auth/users', ['values' => ['username' => 'forged', 'name' => '偽造', 'password' => 'forged-pass', 'roles' => [(string) $beyond->id]]])
        ->assertUnprocessable()->assertJsonValidationErrors('roles.0');
    expect(User::query()->where('username', 'forged')->exists())->toBeFalse();
});

it('stores <key>.view with any ability on that key, so no role holds an ability without view (spec §5.1)', function () {
    // A super admin submits an ability without view.
    $this->actingAs(brumeUser(), 'brume');
    $this->postJson('/admin/auth/roles', ['values' => [
        'name' => '退款', 'slug' => 'refunds', 'permissions' => ['orders.refund', 'brume.users.update'],
    ]])->assertOk();
    expect(Role::query()->where('slug', 'refunds')->firstOrFail()->permissions())
        ->toBe(['brume.users.update', 'brume.users.view', 'orders.refund', 'orders.view']);

    // A locked ability without view (stored earlier) next to the editor unticking orders.view: view stays.
    $editor = brumeUserWith(ESC_ROLE_ADMIN, ['username' => 'editor']);
    $role = escRole('客服', ['orders.delete']);
    $this->actingAs($editor, 'brume');
    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => [
        'name' => '客服', 'slug' => 'support-desk', 'permissions' => [],
    ]])->assertOk();
    expect($role->fresh()->permissions())->toBe(['orders.delete', 'orders.view']);
});
