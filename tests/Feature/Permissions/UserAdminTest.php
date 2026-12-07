<?php

use Brume\BrumeServiceProvider;
use Brume\Facades\Brume;
use Brume\Models\Role;
use Brume\Models\User;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/** The serialized list page of $uri for the signed-in user. */
beforeEach(function () {
    // A catalog with orders.* (and a few more) next to the package's brume.users / brume.roles.
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
});

function uaPage(string $uri): array
{
    return test()->get($uri)->assertOk()->viewData('page')['props']['envelope']['page'];
}

/** @return array<string, array<string, mixed>> the form's fields by name, at any depth */
function uaFields(array $nodes): array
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

/** @return array<int|string, array<string, mixed>> list rows by id */
function uaRows(array $list): array
{
    return array_column($list['rows'], null, 'id');
}

function uaAction(string $key, int $id): TestResponse
{
    return test()->postJson("/admin/auth/users/_brume/actions/{$key}", ['target' => 'row', 'ids' => [$id]]);
}

it('registers the admin page under brume.auth.users.* with the reserved brume.users key', function () {
    app()->setLocale('zh_TW');
    expect(Route::has('brume.auth.users.index'))->toBeTrue()
        ->and(Route::has('brume.auth.users.update'))->toBeTrue()
        ->and(route('brume.auth.users.index', absolute: false))->toBe('/admin/auth/users')
        ->and(Route::getRoutes()->getByName('brume.auth.users.index')->gatherMiddleware())->toContain('brume.auth', 'brume.authorize');

    $resource = Brume::permissions()->resource('brume.users');
    expect($resource['label'])->toBe('管理員')
        ->and(array_column($resource['abilities'], 'key'))->toBe(['view', 'create', 'update', 'delete', 'export']);
});

it('sends guests to the login page and refuses a role without brume.users.view', function () {
    $this->get('/admin/auth/users')->assertRedirect('/admin/login');

    $this->actingAs(brumeUserWith(['orders.view']), 'brume');
    $this->get('/admin/auth/users')->assertForbidden();
    $this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->assertForbidden();

    $this->actingAs(brumeUserWith(['brume.users.view'], ['username' => 'viewer']), 'brume');
    $this->get('/admin/auth/users')->assertOk();
    $this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->assertForbidden();
});

it('lists account, name, roles, super, status and created time, searchable and filterable by role', function () {
    $me = brumeUser();
    $support = Role::query()->forceCreate(['name' => '客服', 'slug' => 'support']);
    $stock = Role::query()->forceCreate(['name' => '倉管', 'slug' => 'stock']);
    $amy = brumeUser(['username' => 'amy', 'name' => '王小美'], super: false);
    $amy->roles()->attach([$support->id, $stock->id]);
    $ben = brumeUser(['username' => 'ben', 'name' => '李大明', 'disabled_at' => now()], super: false);
    $ben->roles()->attach($stock->id);
    $this->actingAs($me, 'brume');

    $list = uaPage('/admin/auth/users');
    $rows = uaRows($list);

    expect(array_column($list['columns'], 'label'))->toBe(['帳號', '名稱', '角色', '超級管理員', '狀態', '建立時間'])
        ->and($rows[$amy->id]['username'])->toBe('amy')
        ->and($rows[$amy->id]['roles'])->toBe('客服、倉管')
        ->and($rows[$amy->id]['status'])->toBe('啟用')
        ->and($rows[$ben->id]['status'])->toBe('停用')
        ->and($list['quickSearch'] ?? null)->not->toBeNull()
        ->and(array_column($list['actions']['row'], 'key'))->toBe(['disable', 'enable'])
        ->and(collect($list['actions']['batch'] ?? [])->pluck('key')->all())->not->toContain('delete');

    expect(array_keys(uaRows(uaPage('/admin/auth/users?q='.urlencode('李大')))))->toBe([$ben->id]);
    expect(array_keys(uaRows(uaPage('/admin/auth/users?q=amy'))))->toBe([$amy->id]);
    expect(array_keys(uaRows(uaPage('/admin/auth/users?filter[role]='.$support->id))))->toBe([$amy->id]);
    expect(array_keys(uaRows(uaPage('/admin/auth/users?filter[role]='.$stock->id))))->toEqualCanonicalizing([$amy->id, $ben->id]);
});

it('offers disable on enabled rows and enable on disabled rows, and has no delete', function () {
    $me = brumeUser();
    $amy = brumeUser(['username' => 'amy'], super: false);
    $ben = brumeUser(['username' => 'ben', 'disabled_at' => now()], super: false);
    $this->actingAs($me, 'brume');

    $rows = uaRows(uaPage('/admin/auth/users'));
    expect($rows[$amy->id]['_meta']['actions'])->toBe(['disable'])
        ->and($rows[$ben->id]['_meta']['actions'])->toBe(['enable']);

    uaAction('disable', $amy->id)->assertOk();
    expect($amy->fresh()->isDisabled())->toBeTrue();
    uaAction('enable', $ben->id)->assertOk();
    expect($ben->fresh()->isDisabled())->toBeFalse();

    // Already disabled: the disable action is not offered on that row.
    uaAction('disable', $amy->id)->assertForbidden();
    $this->postJson('/admin/auth/users/_brume/actions/delete', ['target' => 'row', 'ids' => [$amy->id]])->assertNotFound();
    expect(User::query()->find($amy->id))->not->toBeNull();
});

it('shows a super admin the form fields with the super switch, and emits a valid schema', function () {
    $this->actingAs(brumeUser(), 'brume');

    $create = $this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->assertOk()->json();
    $fields = uaFields($create['page']['form']['nodes']);

    expect(array_map(fn ($f) => $f['label'], $fields))->toBe([
        'username' => '帳號', 'name' => '名稱', 'avatar' => '頭像', 'password' => '密碼', 'roles' => '角色', 'is_super' => '超級管理員',
    ])
        ->and($fields['password']['required'] ?? false)->toBeTrue()
        ->and($fields['roles']['type'])->toBe('multipleSelect')
        ->and($fields['is_super']['type'])->toBe('switch')
        ->and(JsonSchema::errors($create, 'PageEnvelope'))->toBe([]);
});

it('creates an admin with a hashed password, roles and the super flag', function () {
    $this->actingAs(brumeUser(), 'brume');
    $role = Role::query()->forceCreate(['name' => '客服', 'slug' => 'support']);

    $this->postJson('/admin/auth/users', ['values' => [
        'username' => 'carol', 'name' => '陳小華', 'password' => 'carol-secret', 'roles' => [(string) $role->id], 'is_super' => true,
    ]])->assertOk();

    $carol = User::query()->where('username', 'carol')->firstOrFail();
    expect(Hash::check('carol-secret', $carol->password))->toBeTrue()
        ->and($carol->isSuper())->toBeTrue()
        ->and($carol->roles()->pluck('brume_roles.id')->all())->toBe([$role->id]);

    $this->postJson('/admin/auth/users', ['values' => ['username' => 'dave', 'name' => '大衛', 'password' => '']])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson('/admin/auth/users', ['values' => ['username' => 'carol', 'name' => '重複', 'password' => 'another-secret']])
        ->assertUnprocessable()->assertJsonValidationErrors('username');
});

it('keeps the password when it is left blank on edit', function () {
    $this->actingAs(brumeUser(), 'brume');
    $amy = brumeUser(['username' => 'amy', 'password' => 'amy-original'], super: false);

    $edit = $this->getJson("/admin/auth/users/{$amy->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json();
    $fields = uaFields($edit['page']['form']['nodes']);
    expect($fields['password']['required'] ?? false)->toBeFalse()
        ->and($edit['page']['values']['password'])->toBe('');

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => '改名', 'password' => '', 'roles' => []]])->assertOk();
    expect($amy->fresh()->name)->toBe('改名')
        ->and(Hash::check('amy-original', $amy->fresh()->password))->toBeTrue();

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => '改名', 'password' => 'amy-changed', 'roles' => []]])->assertOk();
    expect(Hash::check('amy-changed', $amy->fresh()->password))->toBeTrue();
});

it('refuses to disable yourself with a 422, not a 500', function () {
    $me = brumeUser();
    brumeUser(['username' => 'other-super']);
    $this->actingAs($me, 'brume');

    uaAction('disable', $me->id)->assertUnprocessable()->assertJsonPath('message', '不能停用自己。');
    expect($me->fresh()->isDisabled())->toBeFalse();
});

it('refuses to remove your own super flag with a field error', function () {
    $me = brumeUser();
    brumeUser(['username' => 'other-super']);
    $this->actingAs($me, 'brume');

    $this->putJson("/admin/auth/users/{$me->id}", ['values' => ['username' => 'admin', 'name' => '管理員', 'password' => '', 'roles' => [], 'is_super' => false]])
        ->assertUnprocessable()->assertJsonValidationErrors(['is_super' => '不能取消自己的超級管理員。']);
    expect($me->fresh()->isSuper())->toBeTrue();
});

it('lets a super admin remove another super admin while an active super admin remains', function () {
    $me = brumeUser();
    $other = brumeUser(['username' => 'other-super']);
    $this->actingAs($me, 'brume');

    $this->putJson("/admin/auth/users/{$other->id}", ['values' => ['username' => 'other-super', 'name' => '管理員', 'password' => '', 'roles' => [], 'is_super' => false]])->assertOk();
    expect($other->fresh()->isSuper())->toBeFalse();

    uaAction('disable', $other->id)->assertOk();
    expect($other->fresh()->isDisabled())->toBeTrue();
});

it('never leaves the system without an active super admin', function () {
    // The only other super admin is disabled; the editor is the last active one.
    $me = brumeUser();
    brumeUser(['username' => 'retired', 'disabled_at' => now()]);
    $this->actingAs($me, 'brume');

    $this->putJson("/admin/auth/users/{$me->id}", ['values' => ['username' => 'admin', 'name' => '管理員', 'password' => '', 'roles' => [], 'is_super' => false]])
        ->assertUnprocessable()->assertJsonValidationErrors('is_super');
    uaAction('disable', $me->id)->assertUnprocessable();

    expect(User::query()->where('is_super', true)->whereNull('disabled_at')->count())->toBe(1);
});
