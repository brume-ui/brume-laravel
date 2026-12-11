<?php

use Brume\BrumeServiceProvider;
use Brume\Contracts\BrumeUser;
use Brume\Models\Concerns\BrumeAccount;
use Brume\Permissions\Permissions;
use Brume\Support\Assets;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Foundation\Auth\User as FoundationUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Workbench\App\Models\Order;

/** A host auth model that is not Brume's User, but has the same columns and its own disabled check. */
class AuthzHostAdmin extends FoundationUser implements BrumeUser
{
    use BrumeAccount;

    protected $table = 'brume_users';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['disabled_at' => 'datetime', 'is_super' => 'boolean'];
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    public function isSuper(): bool
    {
        return (bool) $this->is_super;
    }
}

const AUTHZ_ALL = ['orders.view', 'orders.create', 'orders.update', 'orders.delete', 'orders.export', 'orders.refund'];

function authzRoutes(): void
{
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
}

function authzUri(string $path, int $id): string
{
    return '/admin/'.str_replace('{id}', (string) $id, $path);
}

beforeEach(fn () => authzRoutes());

dataset('order endpoints', [
    'list page' => ['GET', 'orders', 'view'],
    'form options' => ['GET', 'orders/_brume/form-options', 'view'],
    'record form options' => ['GET', 'orders/{id}/_brume/form-options', 'view'],
    'grid options' => ['GET', 'orders/_brume/options/status', 'view'],
    'reorder items' => ['GET', 'orders/_brume/reorder', 'view'],
    'create' => ['GET', 'orders/create', 'create'],
    'store' => ['POST', 'orders', 'create'],
    'quick create' => ['POST', 'orders/_brume/quick-create', 'create'],
    'upload (new record)' => ['POST', 'orders/_brume/upload', 'create'],
    'edit' => ['GET', 'orders/{id}/edit', 'update'],
    'update' => ['PUT', 'orders/{id}', 'update'],
    'upload (edit)' => ['POST', 'orders/{id}/_brume/upload', 'update'],
    // View at route level (R6); CellUpdater asks update for the unmarked editable column.
    'cells' => ['PATCH', 'orders/_brume/cells/{id}', 'update'],
    'reorder' => ['POST', 'orders/_brume/reorder', 'update'],
    // View at route level (R5); ActionRunner asks update for an action without permission().
    'custom action without a permission' => ['POST', 'orders/_brume/actions/ship', 'update'],
    'export' => ['GET', 'orders/_brume/export', 'export'],
    'delete via action' => ['POST', 'orders/_brume/actions/delete', 'delete'],
]);

it('refuses a role lacking the endpoint permission and lets one holding it through', function (string $method, string $path, string $ability) {
    $uri = authzUri($path, Order::factory()->create()->id);

    $this->actingAs(brumeUserWith(array_values(array_diff(AUTHZ_ALL, ["orders.{$ability}"]))), 'brume');
    $this->json($method, $uri)->assertForbidden()->assertExactJson(['message' => '你沒有權限使用這個功能']);

    $this->actingAs(brumeUserWith(array_values(array_unique(['orders.view', "orders.{$ability}"]))), 'brume');
    expect($this->json($method, $uri)->getStatusCode())->toBeLessThan(500)->not->toBeIn([401, 403]);

    $this->actingAs(brumeUser(['username' => 'root']), 'brume');
    expect($this->json($method, $uri)->getStatusCode())->toBeLessThan(500)->not->toBeIn([401, 403]);
})->with('order endpoints');

it('requires view on every endpoint: the ability alone is refused (Review Focus 1)', function (string $method, string $path, string $ability) {
    $uri = authzUri($path, Order::factory()->create()->id);

    $this->actingAs(brumeUserWith($ability === 'view' ? ['orders.refund'] : ["orders.{$ability}", 'orders.refund']), 'brume');
    $this->json($method, $uri)->assertForbidden();
})->with('order endpoints');

it('refuses the list and the refund action to a role holding orders.refund without orders.view', function () {
    $id = Order::factory()->create()->id;
    $this->actingAs(brumeUserWith(['orders.refund']), 'brume');

    $this->get('/admin/orders')->assertForbidden();
    $this->postJson('/admin/orders/_brume/actions/refund', ['ids' => [$id]])->assertForbidden();
    $this->get('/admin/refunds')->assertForbidden();
});

it('maps every route to the permissions it needs', function () {
    $permissions = app(Permissions::class);
    $required = fn (string $name) => $permissions->requiredFor(Route::getRoutes()->getByName($name));

    expect($required('brume.orders.index'))->toBe(['orders.view'])
        ->and($required('brume.orders.store'))->toBe(['orders.view', 'orders.create'])
        ->and($required('brume.orders.record-upload'))->toBe(['orders.view', 'orders.update'])
        ->and($required('brume.order-stats'))->toBe(['orders.view'])
        ->and($required('brume.refunds'))->toBe(['orders.view', 'orders.refund'])
        ->and($required('brume.audit'))->toBe(['audit.view'])
        ->and($required('brume.nightly'))->toBe(['nightly.view', 'nightly.update'])
        ->and($required('brume.reports'))->toBeNull()
        ->and($required('brume.home'))->toBe([]);

    // The action and cell endpoints need only view at route level: the action's or column's own
    // requirement is checked once it is known (R5, R6).
    $match = fn (string $method, string $uri) => $permissions->requiredFor(Route::getRoutes()->match(Request::create($uri, $method)));
    expect($match('POST', '/admin/orders/_brume/actions/ship'))->toBe(['orders.view'])
        ->and($match('PATCH', '/admin/orders/_brume/cells/1'))->toBe(['orders.view'])
        ->and($match('POST', '/admin/orders/_brume/reorder'))->toBe(['orders.view', 'orders.update']);
});

it('lets any signed-in user open the Brume home page', function () {
    $this->actingAs(brumeUserWith([]), 'brume');

    $this->get('/admin')->assertOk();
});

it('keeps an unmarked plain route to super admins', function () {
    $this->actingAs(brumeUserWith(AUTHZ_ALL), 'brume');
    $this->get('/admin/reports')->assertForbidden();

    $this->actingAs(brumeUser(['username' => 'root']), 'brume');
    $this->get('/admin/reports')->assertOk()->assertSee('reports ok');
});

it('checks a plain route marked with brumePermission() by role', function () {
    $this->actingAs(brumeUserWith(['orders.view']), 'brume');
    $this->get('/admin/order-stats')->assertOk()->assertSee('stats ok');
    $this->get('/admin/refunds')->assertForbidden();

    $this->actingAs(brumeUserWith(['orders.create', 'orders.refund']), 'brume');
    $this->get('/admin/order-stats')->assertForbidden();
    $this->get('/admin/refunds')->assertForbidden();

    $this->actingAs(brumeUserWith(['orders.view', 'orders.refund']), 'brume');
    $this->get('/admin/refunds')->assertOk();
});

it('checks a plain route that is a resource of its own (permissionKey) and one named with a built-in ability', function () {
    $this->actingAs(brumeUserWith(['audit.view']), 'brume');
    $this->get('/admin/audit')->assertOk();
    $this->get('/admin/nightly')->assertForbidden();

    $this->actingAs(brumeUserWith(['nightly.view', 'nightly.update']), 'brume');
    $this->get('/admin/nightly')->assertOk();
    $this->get('/admin/audit')->assertForbidden();
});

it('refuses non-super users an endpoint whose permission the catalog lacks, without an exception', function () {
    $id = Order::factory()->create()->id;

    $this->actingAs(brumeUserWith(['ledger.view']), 'brume');
    $this->get('/admin/ledger')->assertOk();
    $this->patchJson("/admin/ledger/_brume/cells/{$id}")->assertForbidden();

    $this->actingAs(brumeUser(['username' => 'root']), 'brume');
    expect($this->patchJson("/admin/ledger/_brume/cells/{$id}")->status())->toBeLessThan(500)->not->toBe(403);
});

it('refuses on the next request once the role loses the permission (Review Focus 2)', function () {
    $user = brumeUserWith(['orders.view']);
    $this->actingAs($user, 'brume');
    $this->get('/admin/orders')->assertOk();

    $user->roles()->first()->syncPermissions([]);
    $this->get('/admin/orders')->assertForbidden();

    $user->roles()->first()->syncPermissions(['orders.view']);
    $this->get('/admin/orders')->assertOk();

    $user->roles()->detach();
    $this->get('/admin/orders')->assertForbidden();
});

it('ignores permission strings the catalog does not have', function () {
    $this->actingAs(brumeUserWith(['reports.view', 'orders.gone']), 'brume');

    $this->get('/admin/reports')->assertForbidden();
});

it('answers a denied page with the 403 error page, as a full page and as an Inertia visit', function () {
    $this->actingAs(brumeUserWith([]), 'brume');

    $page = [
        'type' => 'error',
        'status' => 403,
        'title' => '你沒有權限使用這個功能',
        'message' => '如果需要使用，請聯絡管理員開通權限。',
        'action' => ['label' => '回到首頁', 'url' => '/admin'],
    ];

    $response = $this->get('/admin/orders')->assertForbidden()->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->component('brume/page')
        ->where('envelope.page', $page)
        ->has('brume.menu'));
    expect(JsonSchema::errors($response->viewData('page')['props']['envelope'], 'PageEnvelope'))->toBe([]);

    $response = $this->get('/admin/reports', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Assets::version()])
        ->assertForbidden()
        ->assertHeader('X-Inertia', 'true');
    expect($response->json('component'))->toBe('brume/page')
        ->and($response->json('props.envelope.page'))->toBe($page);
});

it('puts brume.authorize on the project group right after brume.auth, and not on the package routes', function () {
    $middleware = Route::getRoutes()->getByName('brume.reports')->gatherMiddleware();
    $auth = array_search('brume.auth', $middleware, true);

    expect($auth)->not->toBeFalse()
        ->and($middleware[$auth + 1] ?? null)->toBe('brume.authorize');

    foreach (['brume.home', 'brume.login', 'brume.logout', 'brume.uploads.preview', 'brume.captcha', 'brume.geocode'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->not->toContain('brume.authorize');
    }
});

it('answers an unknown path with the 404 page, not a 403, for a user without permissions', function () {
    $this->actingAs(brumeUserWith([]), 'brume');

    $this->get('/admin/no-such-page')->assertNotFound();
});

it('logs out a disabled user of a host-configured auth model', function () {
    config(['brume.auth.model' => AuthzHostAdmin::class, 'auth.providers.brume.model' => AuthzHostAdmin::class]);
    $admin = AuthzHostAdmin::query()->forceCreate(['username' => 'host', 'password' => 'x', 'name' => 'Host', 'is_super' => true, 'disabled_at' => now()]);

    $this->actingAs($admin, 'brume');

    $this->get('/admin')->assertRedirect('/admin/login');
    $this->assertGuest('brume');
});

/** Runs BrumeServiceProvider::registerPermissionMacros() again. */
function reRegisterPermissionMacros(): void
{
    (fn () => $this->registerPermissionMacros())->call(app()->getProvider(BrumeServiceProvider::class));
}

it('names the plain-route permission macro brumePermission, not permission (spatie/laravel-permission has one)', function () {
    expect(Illuminate\Routing\Route::hasMacro('brumePermission'))->toBeTrue()
        ->and(Illuminate\Routing\Route::hasMacro('permission'))->toBeFalse();
});

it('refuses with a clear message when another package already registered a permissionKey or label route macro', function (string $macro) {
    try {
        Illuminate\Routing\Route::flushMacros();
        Illuminate\Routing\Route::macro($macro, fn () => $this);

        expect(fn () => reRegisterPermissionMacros())->toThrow(LogicException::class, "Route 巨集「{$macro}」已經被其他套件或程式碼註冊");
    } finally {
        Illuminate\Routing\Route::flushMacros();
        reRegisterPermissionMacros();
    }

    // Brume registering its own macros again (a second boot in the same process) is fine.
    reRegisterPermissionMacros();
    expect(Illuminate\Routing\Route::hasMacro('permissionKey'))->toBeTrue();
})->with(['permissionKey', 'label']);
