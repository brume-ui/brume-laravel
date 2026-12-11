<?php

use Brume\Facades\Brume;
use Brume\Models\Setting;
use Brume\Settings\SettingsStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The next request: a fresh store instance that has to read the cache or DB again. */
function nextRequest(): SettingsStore
{
    app()->forgetInstance(SettingsStore::class);

    return app(SettingsStore::class);
}

beforeEach(function () {
    config(['brume.settings.cache_store' => 'file']);
    // Held here because a test may replace the Cache facade with a mock.
    $this->fileCache = Cache::store('file');
    $this->fileCache->forget('brume:settings:v1');
});

afterEach(fn () => $this->fileCache->forget('brume:settings:v1'));

it('round trips string, int, bool, array and null values', function () {
    $store = app(SettingsStore::class);
    $store->put(['a.str' => 'x', 'a.int' => 5, 'a.bool' => false, 'a.arr' => ['k' => [1, 2]], 'a.null' => null]);

    $all = nextRequest()->all();

    expect($all['a.str'])->toBe('x')
        ->and($all['a.int'])->toBe(5)
        ->and($all['a.bool'])->toBeFalse()
        ->and($all['a.arr'])->toEqual(['k' => [1, 2]])
        ->and($all)->toHaveKey('a.null')
        ->and($all['a.null'])->toBeNull();
});

it('returns the default for a missing key, null and empty string', function () {
    app(SettingsStore::class)->put(['n' => null, 'e' => '']);
    $store = nextRequest();

    expect($store->get('missing', 'd'))->toBe('d')
        ->and($store->get('n', 'd'))->toBe('d')
        ->and($store->get('e', 'd'))->toBe('d')
        ->and(Brume::setting('missing', 'd'))->toBe('d');
});

it('leaves keys it was not given alone', function () {
    $store = app(SettingsStore::class);
    $store->put(['one' => 1, 'two' => 2]);
    $store->put(['two' => 3]);

    expect(nextRequest()->all())->toEqual(['one' => 1, 'two' => 3])
        ->and(Brume::settings())->toEqual(['one' => 1, 'two' => 3]);
});

it('shows the new value to a fresh instance through the file cache', function () {
    $store = app(SettingsStore::class);
    $store->put(['k' => 'old']);
    expect(nextRequest()->get('k'))->toBe('old');

    app(SettingsStore::class)->put(['k' => 'new']);

    expect(nextRequest()->get('k'))->toBe('new');
});

it('returns the default and does not throw when the table is missing', function () {
    Schema::drop('brume_settings');

    expect(nextRequest()->get('k', 'd'))->toBe('d')
        ->and(nextRequest()->all())->toBe([]);
});

it('reads the DB when the cache store throws', function () {
    Setting::query()->insert(['key' => 'k', 'value' => json_encode('db')]);
    $broken = Mockery::mock(Repository::class);
    $broken->shouldReceive('get')->andThrow(new RuntimeException('cache down'));
    $broken->shouldReceive('put')->andThrow(new RuntimeException('cache down'));
    $broken->shouldReceive('forget')->andThrow(new RuntimeException('cache down'));
    Cache::shouldReceive('store')->andReturn($broken);
    $reporter = Mockery::mock(ExceptionHandler::class);
    $reporter->shouldReceive('report')->atLeast()->once();
    app()->instance(ExceptionHandler::class, $reporter);

    expect(nextRequest()->get('k'))->toBe('db');
});

it('memoizes values within a request', function () {
    app(SettingsStore::class)->put(['k' => 'v']);
    $store = nextRequest();
    $store->get('k');

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $store->get('k');
    $store->all();

    expect($queries)->toBe(0);
});

it('does not cache the defaults while the table is missing', function () {
    Schema::drop('brume_settings');
    expect(nextRequest()->get('k', 'd'))->toBe('d')
        ->and($this->fileCache->has('brume:settings:v1'))->toBeFalse();

    Schema::create('brume_settings', function ($table) {
        $table->string('key', 191)->primary();
        $table->json('value')->nullable();
        $table->timestamp('updated_at')->nullable();
    });
    Setting::query()->insert(['key' => 'k', 'value' => json_encode('v')]);

    expect(nextRequest()->get('k'))->toBe('v');
});

it('does not cache anything when the DB read throws', function () {
    $reporter = Mockery::mock(ExceptionHandler::class);
    $reporter->shouldReceive('report')->atLeast()->once();
    app()->instance(ExceptionHandler::class, $reporter);
    DB::listen(fn () => throw new RuntimeException('db down'));

    expect(nextRequest()->get('k', 'd'))->toBe('d')
        ->and($this->fileCache->has('brume:settings:v1'))->toBeFalse();
});

it('writes the cache with a one hour ttl', function () {
    $this->freezeSecond();
    app(SettingsStore::class)->put(['k' => 'v']);
    nextRequest()->all();

    $this->travel(3599)->seconds();
    expect($this->fileCache->has('brume:settings:v1'))->toBeTrue();
    $this->travel(2)->seconds();
    expect($this->fileCache->has('brume:settings:v1'))->toBeFalse();
});
