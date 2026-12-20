<?php

use Brume\Facades\Brume;
use Brume\Models\OperationLog;
use Brume\OperationLog\Masker;
use Brume\OperationLog\OperationLogger;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/** Makes every log insert fail with a real QueryException, without DDL (MySQL commits DDL implicitly). */
function failOperationLogWrites(): void
{
    OperationLog::creating(fn () => DB::table('brume_no_such_table')->insert(['x' => 1]));
}

afterEach(fn () => OperationLog::flushEventListeners());

/** The daily model:prune events the schedule holds for OperationLog. */
function operationLogPruneEvents(): array
{
    app()->forgetInstance(Schedule::class);

    return array_values(array_filter(
        app(Schedule::class)->events(),
        fn (Event $event) => str_contains($event->command, 'model:prune') && str_contains($event->command, 'OperationLog'),
    ));
}

it('creates the table with exactly the spec columns', function () {
    expect(Schema::getColumnListing('brume_operation_logs'))->toEqualCanonicalizing([
        'id', 'operation_id', 'user_id', 'username', 'event', 'permission', 'resource', 'record_key', 'changes', 'ip', 'user_agent', 'created_at',
    ]);

    $indexed = collect(Schema::getIndexes('brume_operation_logs'))->pluck('columns')->all();
    expect($indexed)->toContain(['created_at'], ['user_id'], ['event'], ['resource', 'created_at']);
});

it('writes a row with the request context', function () {
    $user = brumeUser();
    $this->actingAs($user, 'brume');
    request()->headers->set('User-Agent', str_repeat('a', 600));

    Brume::log('custom', ['resource' => 'orders', 'record_key' => [3, 4], 'changes' => ['status' => ['old' => 'a', 'new' => 'b']]]);

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('custom')
        ->and($log->username)->toBe('admin')
        ->and($log->user_id)->toBe($user->id)
        ->and($log->resource)->toBe('orders')
        ->and($log->permission)->toBeNull()
        ->and($log->record_key)->toBe('3,4')
        ->and($log->changes)->toEqual(['status' => ['old' => 'a', 'new' => 'b']])
        ->and($log->ip)->toBe('127.0.0.1')
        ->and($log->user_agent)->toBe(str_repeat('a', 512))
        ->and($log->created_at)->not->toBeNull()
        ->and(Schema::hasColumn('brume_operation_logs', 'updated_at'))->toBeFalse();
});

it('stores a single key as a string and empty changes as null', function () {
    $this->actingAs(brumeUser(), 'brume');

    Brume::log('custom', ['record_key' => 7, 'changes' => []]);

    $log = OperationLog::query()->sole();
    expect($log->record_key)->toBe('7')
        ->and($log->changes)->toBeNull()
        ->and(DB::table('brume_operation_logs')->value('changes'))->toBeNull();
});

it('takes the user and username from the context', function () {
    $this->actingAs(brumeUser(), 'brume');

    Brume::log('login_failed', ['user' => null, 'username' => 'nobody']);
    Brume::log('custom', ['user' => brumeUser(['username' => 'other'])]);

    [$failed, $other] = OperationLog::query()->orderBy('id')->get()->all();
    expect($failed->user_id)->toBeNull()
        ->and($failed->username)->toBe('nobody')
        ->and($other->username)->toBe('other');
});

it('masks sensitive keys at any depth', function () {
    config(['brume.operation_log.mask' => ['id_number']]);
    $this->actingAs(brumeUser(), 'brume');

    Brume::log('custom', ['changes' => [
        'name' => ['old' => 'a', 'new' => 'b'],
        'password' => 'clear-1',
        'API_TOKEN' => 'clear-2',
        'items' => [['client_secret' => 'clear-3', 'label' => 'kept']],
        'profile' => ['id_number' => 'clear-4'],
    ]]);

    $raw = DB::table('brume_operation_logs')->value('changes');
    expect(OperationLog::query()->sole()->changes)->toEqual([
        'name' => ['old' => 'a', 'new' => 'b'],
        'password' => '***',
        'API_TOKEN' => '***',
        'items' => [['client_secret' => '***', 'label' => 'kept']],
        'profile' => ['id_number' => '***'],
    ]);
    foreach (['clear-1', 'clear-2', 'clear-3', 'clear-4'] as $clear) {
        expect($raw)->not->toContain($clear);
    }
});

it('masks every value under a sensitive key and keeps the old/new shape', function () {
    $masker = new Masker;

    expect($masker->mask(['password' => ['old' => null, 'new' => 'clear'], 'secrets' => [], 'token' => [['a' => 1]]]))
        ->toBe(['password' => ['old' => '***', 'new' => '***'], 'secrets' => '***', 'token' => [['a' => '***']]])
        ->and($masker->isSensitive('Password_Confirmation'))->toBeTrue()
        ->and($masker->isSensitive('name'))->toBeFalse()
        ->and($masker->isSensitive('id_number'))->toBeFalse();
});

it('writes nothing when disabled', function () {
    config(['brume.operation_log.enabled' => false]);
    $this->actingAs(brumeUser(), 'brume');

    Brume::log('custom');

    expect(OperationLog::query()->count())->toBe(0);
});

it('never throws when the write fails', function () {
    failOperationLogWrites();
    Exceptions::fake();
    $this->actingAs(brumeUser(), 'brume');

    Brume::log('custom');
    Brume::log('custom');

    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(QueryException::class);
});

it('writes under a savepoint inside an open transaction, so a failed write leaves it usable', function () {
    failOperationLogWrites();
    Exceptions::fake();
    $this->actingAs($user = brumeUser(), 'brume');
    $rolledBack = 0;
    Events::listen(TransactionRolledBack::class, function () use (&$rolledBack) {
        $rolledBack++;
    });

    DB::transaction(function () use ($user) {
        Brume::log('custom');
        // PostgreSQL would refuse every further query of an aborted transaction; the savepoint rollback prevents that.
        DB::table('brume_users')->where('id', $user->id)->update(['name' => '交易後']);
    });

    expect($rolledBack)->toBe(1)
        ->and(DB::table('brume_users')->where('id', $user->id)->value('name'))->toBe('交易後');
    Exceptions::assertReportedCount(1);
});

it('reports every failure that is not a query error', function () {
    Exceptions::fake();
    $this->actingAs(brumeUser(), 'brume');

    Brume::log('custom', ['record_key' => [new stdClass]]);
    Brume::log('custom', ['record_key' => [new stdClass]]);

    Exceptions::assertReportedCount(2);
    expect(OperationLog::query()->count())->toBe(0);
});

it('prunes rows older than the retention', function () {
    config(['brume.operation_log.retention_days' => 180]);
    OperationLog::query()->forceCreate(['username' => 'a', 'event' => 'login', 'created_at' => now()->subDays(181)]);
    $recent = OperationLog::query()->forceCreate(['username' => 'a', 'event' => 'login', 'created_at' => now()->subDays(179)]);

    $this->artisan('model:prune', ['--model' => [OperationLog::class]])->assertExitCode(0);

    expect(OperationLog::query()->pluck('id')->all())->toBe([$recent->id]);
});

it('keeps every row when the retention is 0 or null', function (?int $days) {
    config(['brume.operation_log.retention_days' => $days]);
    OperationLog::query()->forceCreate(['username' => 'a', 'event' => 'login', 'created_at' => now()->subDays(3000)]);
    OperationLog::query()->forceCreate(['username' => 'a', 'event' => 'login', 'created_at' => now()->subDays(179)]);

    $this->artisan('model:prune', ['--model' => [OperationLog::class]])->assertExitCode(0);

    expect(OperationLog::query()->count())->toBe(2);
})->with([0, null]);

it('schedules the daily prune', function () {
    $events = operationLogPruneEvents();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 0 * * *')
        ->and($events[0]->command)->toContain('--model=', OperationLog::class);
});

it('can turn the schedule off', function () {
    config(['brume.operation_log.schedule_prune' => false]);

    expect(operationLogPruneEvents())->toBe([]);
});

it('answers the resource and permission of a route', function () {
    $logger = app(OperationLogger::class);
    $route = fn (string $name) => Route::getRoutes()->getByName($name);

    expect($logger->routeContext($route('brume.auth.users.update')))
        ->toBe(['resource' => 'brume.users', 'permission' => 'brume.users.update'])
        ->and($logger->routeContext($route('brume.auth.users.index')))
        ->toBe(['resource' => 'brume.users', 'permission' => null])
        ->and($logger->routeContext(null))
        ->toBe(['resource' => null, 'permission' => null]);
});

it('diffs only the changed top-level paths', function () {
    $logger = app(OperationLogger::class);

    expect($logger->diff(
        ['name' => 'a', 'qty' => '1', 'same' => 'x', 'tags' => ['a', 'b'], 'gone' => 'g'],
        ['name' => 'b', 'qty' => 1, 'same' => 'x', 'tags' => ['a', 'b'], 'added' => null, 'new' => 'n'],
    ))->toBe([
        'name' => ['old' => 'a', 'new' => 'b'],
        // Compared as JSON text: "1" and 1 differ.
        'qty' => ['old' => '1', 'new' => 1],
        'new' => ['old' => null, 'new' => 'n'],
        'gone' => ['old' => 'g', 'new' => null],
    ]);
});

it('diffs a create with null old values', function () {
    expect(app(OperationLogger::class)->diff([], ['name' => 'a', 'note' => null]))
        ->toBe(['name' => ['old' => null, 'new' => 'a']]);
});

it('masks a submitted password path and leaves out an empty one', function () {
    $logger = app(OperationLogger::class);

    expect($logger->diff(
        ['pin' => 'hash-old', 'secret_pin' => 'hash', 'name' => 'a'],
        ['pin' => 'hash-new', 'secret_pin' => 'hash', 'name' => 'a'],
        ['pin', 'secret_pin'],
        ['pin' => 'clear-new', 'secret_pin' => ''],
    ))->toBe(['pin' => ['old' => '***', 'new' => '***']])
        ->and($logger->diff(['pin' => 'h'], ['pin' => 'h'], ['pin'], []))->toBe([]);
});

it('masks a submitted password path missing from both snapshots', function () {
    expect(app(OperationLogger::class)->diff(['name' => 'a'], ['name' => 'a'], ['pin'], ['pin' => 'clear-new']))
        ->toBe(['pin' => ['old' => '***', 'new' => '***']]);
});

it('ignores the key order of objects but not the order of lists', function () {
    $logger = app(OperationLogger::class);

    expect($logger->diff(
        ['map' => ['b' => 1, 'a' => ['y' => 2, 'x' => 1]], 'list' => [1, 2]],
        ['map' => ['a' => ['x' => 1, 'y' => 2], 'b' => 1], 'list' => [1, 2]],
    ))->toBe([])
        ->and($logger->diff(['list' => [1, 2]], ['list' => [2, 1]]))
        ->toBe(['list' => ['old' => [1, 2], 'new' => [2, 1]]]);
});

it('cuts an event longer than 32 characters', function () {
    $this->actingAs(brumeUser(), 'brume');

    Brume::log(str_repeat('事', 40));

    expect(OperationLog::query()->sole()->event)->toBe(str_repeat('事', 32));
});
