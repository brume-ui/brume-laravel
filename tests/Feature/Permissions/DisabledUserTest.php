<?php

use Brume\Support\Assets;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    RateLimiter::clear('brume-login:admin|127.0.0.1');
});

it('refuses a disabled user with the same error as a wrong password', function () {
    brumeUser(['disabled_at' => now()]);

    $this->from('/admin/login')
        ->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password'])
        ->assertRedirect('/admin/login')
        ->assertSessionHasErrors(['username' => '帳號或密碼不正確，請再試一次。']);
    $disabledErrors = session('errors')->getBag('default')->toArray();

    $this->assertGuest('brume');

    $this->post('/admin/login', ['username' => 'admin', 'password' => 'wrong']);
    expect(session('errors')->getBag('default')->toArray())->toBe($disabledErrors);
});

it('logs in an enabled user as before', function () {
    brumeUser();

    $this->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password'])->assertRedirect('/admin');
    $this->assertAuthenticated('brume');
});

it('logs out and invalidates the session of a user disabled mid-session (page request)', function () {
    $user = brumeUser();
    $this->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password']);
    $this->get('/admin')->assertOk();
    $sessionId = session()->getId();

    $user->forceFill(['disabled_at' => now()])->save();
    Auth::forgetGuards(); // the test process keeps the guard's user between requests; a real request starts clean

    $this->get('/admin')->assertRedirect('/admin/login');
    $this->assertGuest('brume');
    expect(session()->getId())->not->toBe($sessionId);
});

it('answers an XHR from a user disabled mid-session with a 401 JSON', function (array $headers) {
    $user = brumeUser();
    $this->post('/admin/login', ['username' => 'admin', 'password' => 'secret-password']);
    $user->forceFill(['disabled_at' => now()])->save();
    Auth::forgetGuards(); // the test process keeps the guard's user between requests; a real request starts clean

    $this->withHeaders($headers + ['X-Inertia-Version' => (string) Assets::version()])->get('/admin')
        ->assertStatus(401)
        ->assertJsonStructure(['message']);
    $this->assertGuest('brume');
})->with([
    'inertia' => [['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']],
    'json' => [['Accept' => 'application/json']],
]);
