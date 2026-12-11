<?php

use Brume\Settings\Branding;
use Brume\Settings\SettingsStore;
use Brume\Support\Color;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Storage::fake('public');
    config(['brume.uploads.disk' => 'public', 'brume.settings.cache_store' => 'array']);
});

it('shares stored settings over config on an admin page', function () {
    Storage::disk('public')->put('brume/logo.png', 'x');
    app(SettingsStore::class)->put([
        'brume.name' => 'Acme',
        'brume.logo' => 'brume/logo.png',
        'brume.accent' => '#123456',
        'brume.menu_position' => 'top',
    ]);
    $this->actingAs(brumeUser(), 'brume');

    $this->get('/admin')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('brume.app.name', 'Acme')
        ->where('brume.app.logo', Storage::disk('public')->url('brume/logo.png'))
        ->where('brume.app.layout.accent', '#123456')
        ->where('brume.app.layout.menuPosition', 'top'));
});

it('shares stored settings on the login page and in the html accent', function () {
    app(SettingsStore::class)->put(['brume.name' => 'Acme', 'brume.accent' => '#123456']);

    $response = $this->get('/admin/login');

    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('brume.app.name', 'Acme')
        ->where('brume.app.logo', null)
        ->where('brume.app.layout.accent', '#123456'));
    $response->assertSee('--br-accent-custom: #123456', false);
});

it('falls back to config when nothing is stored or values are empty', function () {
    app(SettingsStore::class)->put(['brume.name' => '', 'brume.logo' => null, 'brume.accent' => '', 'brume.menu_position' => '']);
    config(['brume.name' => 'FromConfig', 'brume.layout.accent' => '#abcdef', 'brume.layout.menu_position' => 'top']);
    Log::spy();

    $this->get('/admin/login')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('brume.app.name', 'FromConfig')
        ->where('brume.app.logo', null)
        ->where('brume.app.layout.accent', '#abcdef')
        ->where('brume.app.layout.menuPosition', 'top'));

    Log::shouldNotHaveReceived('warning');
});

it('falls back with one warning per bad key per request', function () {
    app(SettingsStore::class)->put([
        'brume.accent' => 'red',
        'brume.menu_position' => 'diagonal',
        'brume.logo' => 'brume/missing.png',
    ]);
    Log::spy();

    $this->get('/admin/login')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('brume.app.layout.accent', Color::DEFAULT_ACCENT)
        ->where('brume.app.layout.menuPosition', 'side')
        ->where('brume.app.logo', null));

    $messages = [];
    Log::shouldHaveReceived('warning')->twice()->withArgs(function ($message) use (&$messages) {
        $messages[] = $message;

        return true;
    });
    expect($messages)->toEqualCanonicalizing([
        __('brume::settings.invalid', ['key' => 'brume.accent']),
        __('brume::settings.invalid', ['key' => 'brume.menu_position']),
    ]);
});

it('warns again on a fresh request', function () {
    app(SettingsStore::class)->put(['brume.accent' => 'red']);
    Log::spy();

    $branding = app(Branding::class);
    $branding->accent();
    $branding->accent();
    app()->forgetInstance(Branding::class);
    app(Branding::class)->accent();

    Log::shouldHaveReceived('warning')->twice();
});

it('treats a non-string name as invalid', function () {
    app(SettingsStore::class)->put(['brume.name' => ['x']]);
    config(['brume.name' => 'FromConfig']);
    Log::spy();

    expect(app(Branding::class)->name())->toBe('FromConfig');
    Log::shouldHaveReceived('warning')->once();
});

it('makes Color::accent follow the setting', function () {
    app(SettingsStore::class)->put(['brume.accent' => '#123456']);

    expect(Color::accent())->toBe('#123456');
});
