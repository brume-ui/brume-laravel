<?php

use Brume\Models\MenuItem;
use Brume\Models\Role;
use Brume\Models\User;
use Brume\Permissions\Permissions;
use Brume\Tests\Support\Accounts\Account;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

it('retains only opted-in host credentials and rotates the session when the admin guard ends', function (bool $sharedModel, bool $revoked, bool $preserve) {
    if ($sharedModel) {
        useOwnAccountsTable();
    }
    config([
        'brume.auth.preserve_session_guards' => $preserve ? ['web', 'brume'] : [],
        'auth.providers.store' => ['driver' => 'eloquent', 'model' => Account::class],
        'auth.guards.web' => ['driver' => 'session', 'provider' => 'store'],
    ]);
    Auth::forgetGuards();
    $admin = $sharedModel ? account() : brumeUser();
    $host = $sharedModel ? $admin : account(['id' => $admin->id, 'is_super' => false, 'is_staff' => false]);
    Route::middleware('web')->group(function () {
        Route::post('/store/sign-in', function (Request $request) {
            abort_unless(Auth::guard('web')->attempt($request->only('email', 'password')), 401);

            return response()->noContent();
        });
        Route::get('/store/profile', fn () => response()->json(['email' => Auth::guard('web')->user()?->email]));
    });
    $this->withCredentials();
    $next = function () {
        $this->withCookie(config('session.cookie'), session()->getId());
        // Laravel tests reuse the Store. A browser request must reload only the cookie's persisted data.
        session()->flush();
        Auth::forgetGuards();
    };
    $this->post('/store/sign-in', ['email' => $host->email, 'password' => 'secret-password'])->assertNoContent();
    $next();
    $this->getJson('/admin/auth/users')->assertUnauthorized();
    $next();
    $this->post('/admin/login', ['username' => $sharedModel ? $admin->email : $admin->username, 'password' => 'secret-password'])->assertRedirect('/admin');
    $next();
    $this->get('/admin')->assertOk();
    $next();
    $this->getJson('/store/profile')->assertJsonPath('email', $host->email);
    $id = session()->getId();
    $token = session()->token();
    $this->withSession([
        'brume.intended' => '/admin/auth/users',
        'marker' => 'admin-secret',
        'password_hash_web' => 'web-hash',
        'password_hash_brume' => 'admin-hash',
    ]);
    session()->save();
    $next();
    if ($revoked) {
        $admin->forceFill(['disabled_at' => now()])->save();
        $this->getJson('/admin/auth/users')->assertUnauthorized();
    } else {
        $this->post('/admin/logout')->assertRedirect('/admin/login');
    }
    expect(session()->getId())->not->toBe($id)
        ->and(session()->token())->not->toBe($token)
        ->and(session('brume.intended'))->toBeNull()
        ->and(session('marker'))->toBeNull()
        ->and(session('password_hash_brume'))->toBeNull()
        ->and(session('password_hash_web'))->toBe($preserve ? 'web-hash' : null);
    $next();
    $this->getJson('/admin/auth/users')->assertUnauthorized();
    $next();
    $this->getJson('/store/profile')->assertJsonPath('email', $preserve ? $host->email : null);
    // The pre-logout cookie cannot recover either login.
    $this->withCookie(config('session.cookie'), $id);
    session()->flush();
    Auth::forgetGuards();
    $this->getJson('/store/profile')->assertJsonPath('email', null);
    $this->getJson('/admin/auth/users')->assertUnauthorized();
})->with([false, true])->with([false, true])->with([false, true]);

it('cannot borrow role names or delegation rights from the same ID on a different account model', function () {
    $admin = brumeUserWith(['brume.roles.view']);
    $host = account(['id' => $admin->id, 'is_super' => false]);
    Gate::define('host.purchase', fn (Account $user) => $user->is($host));
    $permissions = app(Permissions::class);
    expect($host->can('host.purchase'))->toBeTrue()
        ->and($admin->can('brume.roles.view'))->toBeTrue()
        ->and($permissions->allows($host, 'brume.roles.view'))->toBeFalse()
        ->and($permissions->namesFor($host))->toBe([])
        ->and($permissions->grantableBy($host))->toBe([])
        ->and($permissions->permitsRequired($host, []))->toBeFalse()
        ->and($permissions->mayEnter($host))->toBeFalse();
});

it('applies the union of roles and revocation to grouped shell links and real requests', function () {
    $user = brumeUserWith(['brume.users.view']);
    $viewer = $user->roles()->sole();
    $editor = Role::create(['name' => 'Editor', 'slug' => 'editor']);
    $editor->syncPermissions(['brume.users.view', 'brume.users.create', 'brume.roles.view']);
    $user->roles()->attach($editor);
    $this->actingAs($user, 'brume');
    MenuItem::query()->delete();
    $group = MenuItem::create(['type' => 'group', 'title' => 'Staff']);
    $a = MenuItem::create(['type' => 'group', 'title' => 'Cycle A']);
    $b = MenuItem::create(['type' => 'group', 'title' => 'Cycle B', 'parent_id' => $a->id]);
    $a->update(['parent_id' => $b->id]);
    foreach (['users', 'roles'] as $name) {
        MenuItem::create(['type' => 'page', 'target' => 'brume.'.$name, 'title' => $name, 'parent_id' => $group->id]);
    }
    MenuItem::create(['type' => 'page', 'target' => 'brume.users', 'title' => 'Hidden cycle', 'parent_id' => $b->id]);
    $shell = fn () => $this->get('/admin')->assertOk()->viewData('page')['props']['brume']['menu'];
    $both = $shell();
    expect(array_column($both, 'title'))->toBe(['Staff'])
        ->and(array_column($both[0]['children'], 'url'))->toBe(['/admin/auth/users', '/admin/auth/roles']);
    $this->get('/admin/auth/users/create')->assertOk();
    $this->get('/admin/auth/roles')->assertOk();

    $user->roles()->detach($editor->id);
    $this->get('/admin/auth/users')->assertOk();
    $this->getJson('/admin/auth/users/create')->assertForbidden();
    $this->postJson('/admin/auth/users', ['values' => []])->assertForbidden();
    $this->getJson('/admin/auth/roles')->assertForbidden();
    expect(array_column($shell()[0]['children'], 'url'))->toBe(['/admin/auth/users']);

    $viewer->syncPermissions([]);
    expect($shell())->toBe([]);
    $this->getJson('/admin/auth/users')->assertForbidden();
    $user->roles()->attach($editor);
    $this->get('/admin/auth/users/create')->assertOk();
    expect($shell())->toBe($both);
});

it('leaves host gates to the host when a shared account is outside the admin scope', function () {
    useOwnAccountsTable();
    $customer = account(['is_staff' => false, 'is_super' => false]);
    Gate::define('host.purchase', fn (Account $actor) => $actor->is($customer));
    expect($customer->can('host.purchase'))->toBeTrue()
        ->and($customer->can('brume.roles.view'))->toBeFalse()
        ->and(app(Permissions::class)->allows($customer, 'brume.roles.view'))->toBeFalse();
});

class RoleGatedStoreAccount extends User
{
    private bool $checking = false;

    public function canAccessBrume(): bool
    {
        if ($this->checking) {
            throw new LogicException('Recursive admin access check');
        }
        $this->checking = true;
        try {
            return $this->can('brume.roles.view');
        } finally {
            $this->checking = false;
        }
    }
}

it('lets a host decide admission via a catalog ability without recursively checking admission', function () {
    config(['brume.auth.model' => RoleGatedStoreAccount::class, 'auth.providers.brume.model' => RoleGatedStoreAccount::class]);
    Auth::forgetGuards();
    $user = brumeUser(super: false);
    $role = Role::create(['name' => 'Viewer', 'slug' => 'viewer']);
    $role->syncPermissions(['brume.roles.view']);
    $user->roles()->attach($role);
    $this->post('/admin/login', ['username' => $user->username, 'password' => 'secret-password'])->assertRedirect('/admin');
    $this->get('/admin/auth/roles')->assertOk();
    $role->syncPermissions([]);
    $this->getJson('/admin/auth/roles')->assertUnauthorized();
    $this->assertGuest('brume');
});
