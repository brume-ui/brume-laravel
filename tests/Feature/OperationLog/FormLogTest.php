<?php

use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Grid\Actions\Feedback;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\OperationLog;
use Brume\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Workbench\App\Http\Controllers\OrderController;
use Workbench\App\Models\Order;

class OplogRecord extends Model
{
    protected $table = 'oplog_records';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['clients' => 'array', 'meta' => 'array'];
}

/** A test-only form with secrets: an api_token field and a repeater whose rows hold a client_secret. */
function oplogSecretForm(?Model $record = null): Form
{
    $form = Form::make(OplogRecord::class)->forRecord($record)->submitTo('put', '/records')->urls(fn () => ['edit' => '/records/1']);
    $form->text('name');
    $form->text('api_token');
    $form->repeater('clients', 'Clients', function (Form $row) {
        $row->text('label');
        $row->text('client_secret');
    });

    return $form;
}

function oplogOrderValues(Order $order, array $overrides = []): array
{
    return [...$order->only(['customer', 'status', 'category', 'note']), 'amount' => (string) $order->amount, ...$overrides];
}

beforeEach(function () {
    $this->actingAs($this->admin = brumeUser(), 'brume');
    // The workbench 訂單 resource (its routes are only loaded by the dev server).
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(fn () => Route::brumeResource('orders', OrderController::class)->names('brume.orders'));
});

it('logs a create with every value', function () {
    $id = $this->postJson('/admin/orders', ['values' => ['customer' => '王小明', 'amount' => '1250', 'status' => 'paid', 'category' => '家居', 'note' => '']])
        ->assertOk()->json('id');

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('create')
        ->and($log->record_key)->toBe((string) $id)
        ->and($log->user_id)->toBe($this->admin->id)
        ->and($log->username)->toBe('admin')
        ->and($log->resource)->toBe('orders')
        ->and($log->permission)->toBe('orders.create')
        ->and(array_keys($log->changes))->toEqualCanonicalizing(['customer', 'amount', 'status', 'category'])
        ->and($log->changes['customer'])->toEqual(['old' => null, 'new' => '王小明'])
        ->and($log->changes['status'])->toEqual(['old' => null, 'new' => 'paid']);

    // A create always writes, even when nothing was filled in: the null fields are left out, the repeater's empty list is kept.
    app(FormSaver::class)->save(oplogSecretForm(), null, Request::create('/', 'POST', ['values' => []]));

    $empty = OperationLog::query()->orderByDesc('id')->first();
    expect($empty->event)->toBe('create')
        ->and($empty->record_key)->toBe((string) OplogRecord::query()->value('id'))
        ->and($empty->changes)->toEqual(['clients' => ['old' => null, 'new' => []]]);
});

it('logs only changed fields on update', function () {
    $order = Order::factory()->create(['status' => 'pending', 'note' => '原本的備註']);

    $this->putJson("/admin/orders/{$order->id}", ['values' => oplogOrderValues($order, ['status' => 'paid'])])->assertOk();

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('update')
        ->and($log->record_key)->toBe((string) $order->id)
        ->and($log->changes)->toEqual(['status' => ['old' => 'pending', 'new' => 'paid']]);
});

it('does not log an unchanged save', function () {
    $order = Order::factory()->create();

    $this->putJson("/admin/orders/{$order->id}", ['values' => oplogOrderValues($order)])->assertOk();

    expect(OperationLog::query()->count())->toBe(0);
});

it('does not log a cancelled or invalid save', function () {
    $order = Order::factory()->create(['customer' => '原客戶']);

    $this->putJson("/admin/orders/{$order->id}", ['values' => oplogOrderValues($order, ['customer' => ''])])
        ->assertUnprocessable();
    $this->postJson('/admin/orders', ['values' => ['customer' => '', 'amount' => '100']])->assertUnprocessable();

    $record = OplogRecord::query()->create(['name' => 'a']);
    $cancelling = oplogSecretForm($record);
    $cancelling->saving(fn () => Feedback::toast('warning', '不存'));
    $result = app(FormSaver::class)->save($cancelling, $record, Request::create('/', 'PUT', ['values' => ['name' => 'b']]));

    $throwing = oplogSecretForm($record);
    $throwing->saved(fn () => throw new RuntimeException('boom'));
    expect(fn () => app(FormSaver::class)->save($throwing, $record, Request::create('/', 'PUT', ['values' => ['name' => 'c']])))
        ->toThrow(RuntimeException::class, 'boom');

    expect($result['cancelled'])->toBeTrue()
        ->and($record->fresh()->name)->toBe('a')
        ->and(OperationLog::query()->count())->toBe(0);
});

it('masks password and secret fields', function () {
    $amy = brumeUser(['username' => 'amy', 'name' => 'Amy', 'is_super' => false]);

    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy', 'password' => 'clear-password-1', 'roles' => []]])->assertOk();
    $this->putJson("/admin/auth/users/{$amy->id}", ['values' => ['username' => 'amy', 'name' => 'Amy 2', 'password' => '', 'roles' => []]])->assertOk();

    [$changed, $kept] = OperationLog::query()->orderBy('id')->get()->all();
    expect($changed->resource)->toBe('brume.users')
        ->and($changed->changes)->toEqual(['password' => ['old' => '***', 'new' => '***']])
        ->and($kept->changes)->toEqual(['name' => ['old' => 'Amy', 'new' => 'Amy 2']]);

    $record = OplogRecord::query()->create(['name' => 'a', 'api_token' => 'clear-token-old', 'clients' => []]);
    app(FormSaver::class)->save(oplogSecretForm($record), $record, Request::create('/', 'PUT', ['values' => [
        'name' => 'a',
        'api_token' => 'clear-token-new',
        'clients' => [['_brume' => ['key' => 'k1'], 'label' => 'shop', 'client_secret' => 'clear-secret-1']],
    ]]));

    $log = OperationLog::query()->orderByDesc('id')->first();
    expect($log->changes['api_token'])->toEqual(['old' => '***', 'new' => '***'])
        ->and($log->changes['clients']['new'][0]['client_secret'])->toBe('***')
        ->and($log->changes['clients']['new'][0]['label'])->toBe('shop');
    foreach (['clear-password-1', 'clear-token-old', 'clear-token-new', 'clear-secret-1'] as $clear) {
        expect(DB::table('brume_operation_logs')->where('changes', 'like', "%{$clear}%")->count())->toBe(0);
    }
});

it('records resource and permission', function () {
    $order = Order::factory()->create(['status' => 'pending']);
    $role = Role::query()->forceCreate(['name' => '倉管', 'slug' => 'stock']);

    $this->putJson("/admin/orders/{$order->id}", ['values' => oplogOrderValues($order, ['status' => 'paid'])])->assertOk();
    $this->putJson("/admin/auth/roles/{$role->id}", ['values' => ['name' => '倉儲', 'slug' => 'stock', 'permissions' => []]])->assertOk();

    [$orderLog, $roleLog] = OperationLog::query()->orderBy('id')->get()->all();
    expect($orderLog->resource)->toBe('orders')
        ->and($orderLog->permission)->toBe('orders.update')
        ->and($roleLog->resource)->toBe('brume.roles')
        ->and($roleLog->permission)->toBe('brume.roles.update')
        ->and($roleLog->changes['name'])->toEqual(['old' => '倉管', 'new' => '倉儲']);
});

it('logs quick create', function () {
    $id = $this->postJson('/admin/orders/_brume/quick-create', ['values' => ['customer' => '快速客戶', 'amount' => '80']])
        ->assertOk()->json('id');

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('quick_create')
        ->and($log->record_key)->toBe((string) $id)
        ->and($log->resource)->toBe('orders')
        ->and($log->permission)->toBe('orders.create')
        ->and($log->changes['customer'])->toEqual(['old' => null, 'new' => '快速客戶']);
});

it('still saves, and logs no changes, when the values cannot be read for the log', function () {
    Exceptions::fake();
    $record = OplogRecord::query()->create(['name' => 'a']);
    $form = oplogSecretForm($record);
    // Fails only on the saved row: the after snapshot is the first read of it.
    $form->text('label')->value(fn (?OplogRecord $r) => $r?->name === 'b' ? throw new RuntimeException('reader failed') : 'x');

    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => ['name' => 'b']]));

    $log = OperationLog::query()->sole();
    expect($record->fresh()->name)->toBe('b')
        ->and($log->event)->toBe('update')
        ->and($log->changes)->toBeNull();
    Exceptions::assertReportedCount(1);
});

it('still saves when the table is missing', function () {
    withoutOperationLogTable(function () {
        Exceptions::fake();
        $order = Order::factory()->create(['status' => 'pending']);

        $this->putJson("/admin/orders/{$order->id}", ['values' => oplogOrderValues($order, ['status' => 'paid'])])
            ->assertOk()->assertJsonPath('id', $order->id);

        expect($order->fresh()->status)->toBe('paid');
        // The log insert itself failed on the missing table; nothing else went wrong around it.
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'brume_operation_logs'));
        Exceptions::assertReportedCount(1);
    });
});

it('still saves, and logs no changes, when a snapshot query fails', function () {
    Exceptions::fake();
    $record = OplogRecord::query()->create(['name' => 'a']);
    $form = oplogSecretForm($record);
    // Queries a missing table on the saved row only. The snapshot runs under a savepoint, so the failed query is rolled
    // back to it (PostgreSQL would otherwise abort the whole save transaction).
    $form->text('label')->value(fn (?OplogRecord $r) => $r?->name === 'b' ? DB::table('no_such_table')->value('id') : 'x');

    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => ['name' => 'b']]));

    expect($record->fresh()->name)->toBe('b')
        ->and(OperationLog::query()->sole()->changes)->toBeNull();
    Exceptions::assertReportedCount(1);
});

it('masks a password field inside a repeater by its type', function () {
    $record = OplogRecord::query()->create(['name' => 'a', 'clients' => []]);
    $form = Form::make(OplogRecord::class)->forRecord($record)->submitTo('put', '/records')->urls(fn () => ['edit' => '/records/1']);
    $form->repeater('clients', 'Clients', function (Form $row) {
        $row->text('label');
        $row->password('pin');
    });

    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => [
        'clients' => [['_brume' => ['key' => 'k1'], 'label' => 'shop', 'pin' => 'clear-pin-1']],
    ]]));

    $stored = $record->fresh()->clients[0]['pin'];
    $raw = DB::table('brume_operation_logs')->value('changes');
    $row = OperationLog::query()->sole()->changes['clients']['new'][0];
    // The row stores the pin's hash, which the log must not copy either.
    expect($stored)->toBeString()->not->toBeEmpty()
        ->and($row['label'])->toBe('shop')
        ->and($row['pin'])->toBe('***')
        ->and($raw)->not->toContain('clear-pin-1')
        ->and($raw)->not->toContain(trim(json_encode($stored), '"'));
});

it('masks a password field in a repeater nested under embeds by its type', function () {
    $record = OplogRecord::query()->create(['name' => 'a', 'meta' => ['clients' => []]]);
    $form = Form::make(OplogRecord::class)->forRecord($record)->submitTo('put', '/records')->urls(fn () => ['edit' => '/records/1']);
    $form->embeds('meta', 'Meta', function (Form $meta) {
        $meta->repeater('clients', 'Clients', function (Form $row) {
            $row->text('label');
            $row->password('pin');
        });
    });

    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => [
        'meta' => ['clients' => [['_brume' => ['key' => 'k1'], 'label' => 'shop', 'pin' => 'clear-pin-2']]],
    ]]));

    $stored = $record->fresh()->meta['clients'][0]['pin'];
    $raw = DB::table('brume_operation_logs')->value('changes');
    $changes = OperationLog::query()->sole()->changes;
    // The key is the top-level segment, holding the whole embed object.
    expect($stored)->toBeString()->not->toBeEmpty()
        ->and(array_keys($changes))->toBe(['meta'])
        ->and($changes['meta']['new']['clients'][0]['label'])->toBe('shop')
        ->and($changes['meta']['new']['clients'][0]['pin'])->toBe('***')
        ->and($raw)->not->toContain('clear-pin-2')
        ->and($raw)->not->toContain(trim(json_encode($stored), '"'));
});

it('masks a password field under embeds by its type', function () {
    $record = OplogRecord::query()->create(['name' => 'a', 'meta' => []]);
    $form = Form::make(OplogRecord::class)->forRecord($record)->submitTo('put', '/records')->urls(fn () => ['edit' => '/records/1']);
    $form->embeds('meta', 'Meta', function (Form $meta) {
        $meta->text('host');
        $meta->password('pin');
    });

    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => [
        'meta' => ['host' => 'shop.test', 'pin' => 'clear-pin-3'],
    ]]));

    $stored = $record->fresh()->meta['pin'];
    $raw = DB::table('brume_operation_logs')->value('changes');
    $changes = OperationLog::query()->sole()->changes;
    // One key, the top-level segment; the password inside it is masked on both sides.
    expect($stored)->toBeString()->not->toBeEmpty()
        ->and($changes)->toEqual(['meta' => [
            'old' => ['host' => null, 'pin' => '***'],
            'new' => ['host' => 'shop.test', 'pin' => '***'],
        ]])
        ->and($raw)->not->toContain('clear-pin-3')
        ->and($raw)->not->toContain(trim(json_encode($stored), '"'));

    // Only the password submitted: still logged, under its top-level key. Submitted empty: unchanged, nothing logged.
    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => ['meta' => ['host' => 'shop.test', 'pin' => 'clear-pin-4']]]));
    app(FormSaver::class)->save($form, $record, Request::create('/', 'PUT', ['values' => ['meta' => ['host' => 'shop.test', 'pin' => '']]]));

    $logs = OperationLog::query()->orderBy('id')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[1]->changes)->toEqual(['meta' => [
            'old' => ['host' => 'shop.test', 'pin' => '***'],
            'new' => ['host' => 'shop.test', 'pin' => '***'],
        ]])
        ->and(DB::table('brume_operation_logs')->where('changes', 'like', '%clear-pin-4%')->count())->toBe(0);
});
