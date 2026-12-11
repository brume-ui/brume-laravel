<?php

use Brume\BrumeServiceProvider;
use Brume\Models\OperationLog;
use Brume\Support\Assets;
use Brume\Tests\Support\Accounts\Account;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Foundation\Auth\User as BareUser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia;

/** A row of the shared accounts table: staff by default, `is_staff: false` for a customer. */
function account(array $attributes = []): Account
{
    return Account::query()->forceCreate([
        'email' => 'staff@example.test',
        'name' => '員工',
        'password' => 'secret-password',
        'is_staff' => true,
        'is_super' => true,
        ...$attributes,
    ]);
}

/** The login form's errors, as the next page would show them. */
function loginErrors(): array
{
    return session('errors')->getBag('default')->toArray();
}

beforeEach(function () {
    config([
        'brume.auth.model' => Account::class,
        'brume.auth.table' => 'accounts',
        'brume.auth.username' => 'email',
        'auth.providers.brume.model' => Account::class,
    ]);
    Auth::forgetGuards();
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
