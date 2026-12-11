<?php

use Brume\BrumeServiceProvider;
use Brume\Models\OperationLog;
use Brume\Models\Role;
use Brume\Permissions\Permissions;
use Brume\Support\Assets;
use Brume\Tests\Support\Accounts\Account;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as BareUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;

/** The login form's errors, as the next page would show them. */
function loginErrors(): array
{
    return session('errors')->getBag('default')->toArray();
}

beforeEach(function () {
    useOwnAccountsTable();
    foreach (['staff@example.test', 'customer@example.test'] as $email) {
        RateLimiter::clear("brume-login:{$email}|127.0.0.1");
    }
});

it('tells the login page to ask for an email', function () {
    $response = $this->get('/admin/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('brume/login')
            ->where('loginField', ['label' => 'Email', 'type' => 'email', 'autocomplete' => 'email']));

    $props = $response->viewData('page')['props'];
    expect(JsonSchema::errors(['loginField' => $props['loginField']], 'LoginPageProps'))->toBe([]);
});

it('sends no loginField with the default username column', function () {
    config(['brume.auth.username' => 'username']);

    $this->get('/admin/login')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('brume/login')->missing('loginField'));
});

it('labels the email field in every language', function (string $locale) {
    app()->setLocale($locale);

    expect(__('brume::auth.email_label'))->toBe('Email');
})->with(['zh_TW', 'zh_CN', 'en']);

it('signs a staff member in with their email under the username request key', function () {
    $staff = account();

    $this->post('/admin/login', ['username' => 'staff@example.test', 'password' => 'secret-password'])
        ->assertRedirect('/admin');

    $this->assertAuthenticatedAs($staff, 'brume');
    expect(OperationLog::query()->where('event', 'login')->sole()->username)->toBe('staff@example.test');
});

it('refuses a customer with the right password exactly like a wrong password', function () {
    account(['email' => 'customer@example.test', 'name' => '客戶', 'is_staff' => false, 'is_super' => false]);

    $this->from('/admin/login')
        ->post('/admin/login', ['username' => 'customer@example.test', 'password' => 'secret-password'])
        ->assertRedirect('/admin/login')
        ->assertSessionHasErrors(['username' => '帳號或密碼不正確，請再試一次。']);
    $refused = loginErrors();
    $this->assertGuest('brume');
    expect(RateLimiter::attempts('brume-login:customer@example.test|127.0.0.1'))->toBe(1);

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('login_failed')
        ->and($log->username)->toBe('customer@example.test')
        ->and($log->user_id)->toBeNull();

    $this->from('/admin/login')
        ->post('/admin/login', ['username' => 'customer@example.test', 'password' => 'wrong'])
        ->assertRedirect('/admin/login');
    expect(loginErrors())->toBe($refused)
        ->and(RateLimiter::attempts('brume-login:customer@example.test|127.0.0.1'))->toBe(2);
});

it('asks for a valid email when the value is not one', function () {
    account();

    $this->from('/admin/login')
        ->post('/admin/login', ['username' => 'staff', 'password' => 'secret-password'])
        ->assertRedirect('/admin/login')
        ->assertSessionHasErrors(['username' => '請輸入有效的 Email。']);
    $this->assertGuest('brume');
});

it('asks for the email when it is empty', function () {
    $this->post('/admin/login', ['username' => '', 'password' => 'secret-password'])
        ->assertSessionHasErrors(['username' => '請輸入 Email。']);
});

it('signs a staff member out on the next page request once they lose admin access', function () {
    $staff = account();
    $this->post('/admin/login', ['username' => 'staff@example.test', 'password' => 'secret-password']);
    $this->get('/admin')->assertOk();

    $staff->forceFill(['is_staff' => false])->save();
    Auth::forgetGuards(); // the test process keeps the guard's user between requests; a real request starts clean

    $this->get('/admin')->assertRedirect('/admin/login');
    $this->assertGuest('brume');
});

it('answers an XHR from a staff member who lost admin access with a 401', function (array $headers) {
    $staff = account();
    $this->post('/admin/login', ['username' => 'staff@example.test', 'password' => 'secret-password']);

    $staff->forceFill(['is_staff' => false])->save();
    Auth::forgetGuards();

    $this->withHeaders($headers + ['X-Inertia-Version' => (string) Assets::version()])->get('/admin')
        ->assertStatus(401)
        ->assertJsonStructure(['message']);
    $this->assertGuest('brume');
})->with([
    'form' => [['X-Brume-Form' => '1', 'X-Requested-With' => 'XMLHttpRequest']],
    'inertia' => [['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']],
]);

it('shares the signed-in account through the display methods', function () {
    $staff = account();
    $this->actingAs($staff, 'brume');

    $user = $this->get('/admin')->assertOk()->viewData('page')['props']['brume']['auth']['user'];

    expect($user)->toBe([
        'id' => $staff->id,
        'name' => '員工',
        'username' => 'staff@example.test',
        'avatar' => null,
    ]);
});

it('falls back to the login value when the account has no name', function () {
    $staff = account(['name' => '']);

    expect($staff->brumeDisplayName())->toBe('staff@example.test')
        ->and($staff->brumeAvatarUrl())->toBeNull();
});

it('writes the email as the log row username', function () {
    $this->actingAs(account(), 'brume');

    $this->post('/admin/logout');

    expect(OperationLog::query()->where('event', 'logout')->sole()->username)->toBe('staff@example.test');
});

it('refuses to boot with an auth model that does not implement the contract', function () {
    config(['brume.auth.model' => BareUser::class]);

    expect(fn () => (new BrumeServiceProvider(app()))->boot())->toThrow(
        LogicException::class,
        'brume.auth.model（Illuminate\Foundation\Auth\User）沒有實作 Brume\Contracts\BrumeUser。請在 model 加上 `use Brume\Models\Concerns\BrumeAccount;` 並 `implements BrumeUser`。',
    );
});

it('keeps a signed-in user that is not a BrumeUser out of the admin', function () {
    // A host guard whose provider points at a model outside the contract: fail closed.
    $outsider = (new BareUser)->forceFill(['id' => 1]);

    expect(app(Permissions::class)->mayEnter($outsider))->toBeFalse();

    $this->actingAs($outsider, 'brume');
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->assertGuest('brume');
});

/**
 * Runs $steps against a scratch connection of their own (a new SQLite file, or the MySQL test database under a
 * random table prefix), then drops what they made. The suite's own tables are never touched.
 */
function onScratchConnection(Closure $steps): void
{
    $original = config('database.default');
    $mysql = getenv('BRUME_TEST_DB') === 'mysql';
    $prefix = 'scratch'.bin2hex(random_bytes(3)).'_';
    $file = storage_path("framework/testing/{$prefix}accounts.sqlite");
    if (! $mysql) {
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0755, true);
        }
        touch($file);
    }
    config(['database.connections.scratch' => $mysql
        ? [...config('database.connections.mysql'), 'prefix' => $prefix]
        : ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);
    try {
        $steps(DB::connection('scratch'), Schema::connection('scratch'));
    } finally {
        if ($mysql) {
            $schema = Schema::connection('scratch');
            $schema->disableForeignKeyConstraints();
            foreach ($schema->getTables() as $table) {
                if (str_starts_with($table['name'], $prefix)) {
                    $schema->drop(substr($table['name'], strlen($prefix)));
                }
            }
            $schema->enableForeignKeyConstraints();
        }
        DB::setDefaultConnection($original);
        DB::purge('scratch');
        if (is_file($file)) {
            unlink($file);
        }
    }
}

/** `migrate` (or another migrator command) on the scratch connection, for the given files or folders only. */
function scratchMigrate(string|array $paths, string $command = 'migrate'): void
{
    test()->artisan($command, ['--database' => 'scratch', '--realpath' => true, '--force' => true, '--path' => (array) $paths])->assertSuccessful();
}

it('migrates without a brume_users table and makes no account super', function () {
    onScratchConnection(function ($db, $schema) {
        scratchMigrate(dirname(__DIR__, 2).'/database/migrations/0001_01_00_000000_create_accounts_table.php');
        $db->table('accounts')->insert([
            ['email' => 'staff@example.test', 'name' => '員工', 'password' => 'x', 'is_staff' => true],
            ['email' => 'customer@example.test', 'name' => '客戶', 'password' => 'x', 'is_staff' => false],
        ]);

        scratchMigrate(dirname(__DIR__, 3).'/database/migrations');

        expect($schema->hasTable('brume_users'))->toBeFalse()
            ->and($schema->hasTable('brume_role_user'))->toBeTrue()
            ->and($db->table('accounts')->where('is_super', true)->count())->toBe(0)
            ->and($db->table('accounts')->count())->toBe(2);
    });
});

it('adds the permission columns to an own table that lacks them, and a rollback leaves the table alone', function () {
    config(['brume.auth.table' => 'members']);

    onScratchConnection(function ($db, $schema) {
        $schema->create('members', function (Blueprint $table) {
            $table->id();
            $table->string('email');
        });
        $db->table('members')->insert(['email' => 'staff@example.test']);

        scratchMigrate(dirname(__DIR__, 3).'/database/migrations');

        expect($schema->hasColumns('members', ['is_super', 'disabled_at']))->toBeTrue()
            ->and($schema->hasTable('brume_users'))->toBeFalse()
            ->and((bool) $db->table('members')->value('is_super'))->toBeFalse();

        scratchMigrate(dirname(__DIR__, 3).'/database/migrations', 'migrate:rollback');

        expect($schema->hasTable('members'))->toBeTrue()
            ->and($db->table('members')->count())->toBe(1);
    });
});

/**
 * The suite migrated in default mode, so brume_role_user.user_id points at brume_users: give each account a
 * brume_users row with the same id before roles are attached to it.
 */
function roleKeyRows(Account ...$accounts): void
{
    foreach ($accounts as $account) {
        DB::table('brume_users')->insert(['id' => $account->id, 'username' => "fk-{$account->id}", 'password' => 'x', 'name' => 'x']);
    }
}

/** The 管理員 list page as the signed-in account sees it. */
function ownUsersPage(string $uri = '/admin/auth/users'): array
{
    return test()->get($uri)->assertOk()->viewData('page')['props']['envelope']['page'];
}

/** @return array<string, array<string, mixed>> the form's fields by name, at any depth */
function ownFormFields(array $nodes): array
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

it('lists only staff on the 管理員 page, by login and display name, without 新增', function () {
    $me = account();
    $amy = account(['email' => 'amy@example.test', 'name' => '王小美', 'is_super' => false]);
    $customer = account(['email' => 'customer@example.test', 'name' => '客戶', 'is_staff' => false, 'is_super' => false]);
    $this->actingAs($me, 'brume');

    $list = ownUsersPage();
    $rows = array_column($list['rows'], null, 'id');

    expect(array_keys($rows))->toEqualCanonicalizing([$me->id, $amy->id])
        ->and(array_column($list['columns'], 'label'))->toBe(['帳號', '名稱', '角色', '超級管理員', '狀態', '建立時間'])
        ->and($rows[$amy->id]['email'])->toBe('amy@example.test')
        ->and($rows[$amy->id]['display_name'])->toBe('王小美')
        ->and($list['resource'])->not->toHaveKey('createUrl')
        ->and($list['resource'])->toHaveKey('editUrl');

    expect(array_keys(array_column(ownUsersPage('/admin/auth/users?q=amy')['rows'], null, 'id')))->toBe([$amy->id]);
    expect(array_keys(array_column(ownUsersPage('/admin/auth/users?q=customer')['rows'], null, 'id')))->toBe([]);

    $this->get("/admin/auth/users/{$customer->id}/edit")->assertNotFound();
});

it('answers every create endpoint of the 管理員 page with a 404', function () {
    $this->actingAs(account(), 'brume');

    $this->get('/admin/auth/users/create')->assertNotFound();
    $this->getJson('/admin/auth/users/create', ['X-Brume-Form' => '1'])->assertNotFound();
    $this->postJson('/admin/auth/users', ['values' => ['email' => 'new@example.test', 'name' => '新人', 'password' => 'secret-password']])
        ->assertNotFound();
    $this->getJson('/admin/auth/users/_brume/form-options', ['X-Brume-Form' => '1'])->assertNotFound();

    expect(Account::query()->count())->toBe(1);
});

it('edits only roles, 超級管理員 and 停用, and never writes the account columns', function () {
    $me = account();
    $amy = account(['email' => 'amy@example.test', 'name' => '王小美', 'is_super' => false]);
    $support = Role::query()->forceCreate(['name' => '客服', 'slug' => 'support']);
    roleKeyRows($amy);
    $password = $amy->password;
    $this->actingAs($me, 'brume');

    $edit = $this->getJson("/admin/auth/users/{$amy->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json();
    $fields = ownFormFields($edit['page']['form']['nodes']);
    expect(array_map(fn ($f) => $f['label'], $fields))->toBe(['roles' => '角色', 'is_super' => '超級管理員', 'disabled' => '停用']);

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => [
        'email' => 'hijack@example.test', 'name' => '改名', 'password' => 'changed-password', 'avatar' => 'x.png',
        'roles' => [(string) $support->id], 'is_super' => true, 'disabled' => true,
    ]])->assertOk();

    $amy->refresh();
    expect($amy->email)->toBe('amy@example.test')
        ->and($amy->name)->toBe('王小美')
        ->and($amy->password)->toBe($password)
        ->and($amy->is_super)->toBeTrue()
        ->and($amy->isDisabled())->toBeTrue()
        ->and($amy->roles()->pluck('slug')->all())->toBe(['support']);

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['roles' => [], 'is_super' => false, 'disabled' => false]])->assertOk();
    expect($amy->fresh()->isDisabled())->toBeFalse();
});

it('shows a non-super editor roles and 停用 only', function () {
    account(['email' => 'root@example.test']);
    $editor = account(['email' => 'lead@example.test', 'is_super' => false]);
    $role = Role::query()->forceCreate(['name' => '管理', 'slug' => 'lead']);
    $role->syncPermissions(['brume.users.view', 'brume.users.update']);
    roleKeyRows($editor);
    $editor->roles()->attach($role);
    $amy = account(['email' => 'amy@example.test', 'is_super' => false]);
    $this->actingAs($editor, 'brume');

    $edit = $this->getJson("/admin/auth/users/{$amy->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json();

    expect(array_keys(ownFormFields($edit['page']['form']['nodes'])))->toBe(['roles', 'disabled']);
});

it('refuses to disable yourself from the edit form', function () {
    $me = account();
    $this->actingAs($me, 'brume');

    $this->putJson("/admin/auth/users/{$me->id}", ['values' => ['roles' => [], 'is_super' => true, 'disabled' => true]])
        ->assertStatus(422)
        ->assertJsonPath('errors.disabled.0', '不能停用自己。');
    expect($me->fresh()->isDisabled())->toBeFalse();
});
