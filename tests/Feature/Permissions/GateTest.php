<?php

use Brume\BrumeServiceProvider;
use Brume\Permissions\Permissions;
use Illuminate\Foundation\Auth\User as FoundationUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
});

it('answers a catalog name by role', function () {
    expect(brumeUserWith(['orders.view', 'orders.refund'])->can('orders.refund'))->toBeTrue()
        ->and(brumeUserWith(['orders.view'])->can('orders.refund'))->toBeFalse();
});

it('allows every catalog name to a super admin', function () {
    $super = brumeUser();

    expect($super->can('orders.refund'))->toBeTrue()
        ->and($super->can('orders.delete'))->toBeTrue()
        ->and($super->can('ledger.view'))->toBeTrue();
});

it('denies everything to a disabled user, project gates included', function () {
    Gate::define('something-else', fn () => true);

    foreach ([brumeUser(['disabled_at' => now()]), brumeUserWith(['orders.refund'], ['disabled_at' => now()])] as $user) {
        expect($user->can('orders.refund'))->toBeFalse()
            ->and($user->can('something-else'))->toBeFalse();
    }
});

it('leaves a name outside the catalog to the project gate, for super admins too', function () {
    Gate::define('something-else', fn ($user) => str_starts_with($user->username, 'allowed'));

    expect(brumeUser(['username' => 'allowed-super'])->can('something-else'))->toBeTrue()
        ->and(brumeUser(['username' => 'root'])->can('something-else'))->toBeFalse()
        ->and(brumeUserWith([], ['username' => 'allowed-role'])->can('something-else'))->toBeTrue()
        ->and(brumeUser(['username' => 'other'])->can('undefined-ability'))->toBeFalse();
});

it('leaves a name outside the catalog to the project gate even when a role stores it', function () {
    Gate::define('orders.gone', fn () => false);

    expect(brumeUserWith(['orders.gone'])->can('orders.gone'))->toBeFalse();
});

it('does not decide for users of another model', function () {
    $other = new FoundationUser;
    Gate::define('orders.view', fn () => true);

    expect(Gate::forUser($other)->allows('orders.view'))->toBeTrue()
        ->and(Gate::forUser($other)->allows('orders.refund'))->toBeFalse();
});

it('keeps Brume-internal checks of a name outside the catalog to super admins', function () {
    Gate::define('reports.view', fn () => true);
    $permissions = app(Permissions::class);

    expect($permissions->allows(brumeUser(), 'reports.view'))->toBeTrue()
        ->and($permissions->allows(brumeUserWith(['reports.view'], ['username' => 'x']), 'reports.view'))->toBeFalse()
        ->and($permissions->allows(brumeUserWith(['orders.view'], ['username' => 'y']), 'orders.view'))->toBeTrue()
        ->and($permissions->allows(null, 'orders.view'))->toBeFalse();
});

it('reads a user\'s names once per request', function () {
    $user = brumeUserWith(['orders.view', 'orders.refund']);
    $permissions = app(Permissions::class);

    DB::enableQueryLog();
    $first = $permissions->namesFor($user);
    $second = $permissions->namesFor($user);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($first)->toEqualCanonicalizing(['orders.view', 'orders.refund'])
        ->and($second)->toBe($first)
        ->and($queries)->toBe(1);
});
