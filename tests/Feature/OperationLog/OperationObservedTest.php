<?php

use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\ActionRunner;
use Brume\Grid\Export\XlsxExporter;
use Brume\Grid\Grid;
use Brume\Models\OperationLog;
use Brume\OperationLog\OperationObserved;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ObservedItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];
}

// RefreshDatabase holds an outer transaction open. Use the configured driver's physical
// scratch connection so these assertions see actual commits as well as savepoint rollbacks.
function observeOperations(Closure $test): void
{
    test()->actingAs(brumeUser(), 'brume');
    $events = new ArrayObject;
    Event::listen(OperationObserved::class, function ($notice) use ($events) {
        $events[] = $notice;
    });
    onScratchConnection(function () use ($test, $events) {
        DB::usingConnection('scratch', function () use ($test, $events) {
            $base = __DIR__.'/../../../database/migrations/';
            (require $base.'2026_12_09_000001_create_brume_operation_logs_table.php')->up();
            $upgrade = require $base.'2026_12_21_000001_add_operation_id_to_brume_operation_logs.php';
            $upgrade->up();
            Schema::create('observed_items', function ($table) {
                $table->id();
                $table->string('name');
                $table->string('token')->nullable();
            });
            $test($events, $upgrade);
        });
    });
}

it('publishes metadata only for CRUD, batch actions and completed exports', function () {
    observeOperations(function ($events) {
        $form = Form::make(ObservedItem::class)->id('items')->urls(fn () => ['edit' => '/items/edit']);
        $form->text('name')->required();
        $form->text('token');
        $save = fn ($item, $name) => (new FormSaver)->save($form, $item, Request::create('/', 'POST', ['values' => ['name' => $name, 'token' => 'hidden-token']]));
        $save(null, 'private-name');
        $first = ObservedItem::firstOrFail();
        $save($first, 'changed-name');
        $second = ObservedItem::create(['name' => 'other']);
        $ids = [$first->id, $second->id];
        $grid = Grid::make(ObservedItem::class)->deletable()->exportable();
        $grid->column('name');
        $grid->batchActions(Action::make('approve', 'Approve')->handle(function ($items) {
            foreach ($items as $item) {
                $item->update(['name' => 'approved']);
            }
        }));
        $request = Request::create('/', 'POST', ['target' => 'batch', 'ids' => $ids]);
        $runner = new ActionRunner;
        expect($runner->run($grid, $request, 'approve')->getStatusCode())->toBe(200);
        $stream = (new XlsxExporter)->stream($grid, Request::create('/'));
        expect($events)->toHaveCount(3);
        ob_start();
        try {
            $stream->sendContent();
        } finally {
            ob_end_clean();
        }
        expect($runner->run($grid, $request, 'delete')->getStatusCode())->toBe(200);
        expect(ObservedItem::count())->toBe(0)
            ->and(collect($events)->pluck('event')->all())->toBe(['create', 'update', 'action', 'export', 'delete'])
            ->and(collect($events)->pluck('status')->unique()->all())->toBe(['committed'])
            ->and(collect($events)->pluck('count')->all())->toBe([1, 1, 2, 2, 2])
            ->and($events[2]->target)->toBe('batch')
            ->and(OperationLog::count())->toBe(5)
            ->and(json_encode($events))->not->toContain('private-name', 'hidden-token', 'changed-name', 'approved')
            ->and(json_encode(OperationLog::all()))->not->toContain('hidden-token');
    });
});

it('distinguishes failed validation, vetoed writes and a successful retry with the same trusted id', function () {
    observeOperations(function ($events) {
        $item = ObservedItem::create(['name' => 'initial']);
        $form = Form::make(ObservedItem::class)->id('items')->urls(fn () => ['edit' => '/edit']);
        $form->text('name')->required();
        $reject = true;
        $form->saved(function () use (&$reject) {
            if ($reject) {
                throw new RuntimeException('sensitive rollback text');
            }
        });
        $save = function ($name) use ($item, $form) {
            $request = Request::create('/', 'PUT', ['values' => ['name' => $name]]);
            $request->attributes->set('brume.operation_id', 'private-retry');
            (new FormSaver)->save($form, $item->fresh(), $request);
        };
        expect(fn () => $save(''))->toThrow(ValidationException::class);
        expect(fn () => $save('not saved'))->toThrow(RuntimeException::class, 'sensitive rollback text');
        expect($item->fresh()->name)->toBe('initial')->and(OperationLog::count())->toBe(0);
        $reject = false;
        $save('accepted');
        expect($item->fresh()->name)->toBe('accepted')
            ->and(collect($events)->pluck('status')->all())->toBe(['failed', 'rolled_back', 'committed'])
            ->and(collect($events)->pluck('operationId')->unique()->all())->toBe([OperationLog::sole()->operation_id])
            ->and(json_encode($events))->not->toContain('private-retry', 'sensitive rollback text', 'not saved', 'accepted');
    });
});

it('announces the actual outer transaction outcome and permits a rolled-back id again', function () {
    observeOperations(function ($events) {
        $context = ['operation_id' => 'id', 'resource' => 'orders', 'record_key' => 7];
        DB::beginTransaction();
        DB::transaction(fn () => Brume::log('update', $context));
        expect($events)->toHaveCount(0)->and(OperationLog::count())->toBe(1);
        DB::rollBack();
        expect($events[0]->status)->toBe('rolled_back')->and(OperationLog::count())->toBe(0);
        DB::transaction(function () use ($context, $events) {
            Brume::log('update', $context);
            Brume::log('update', $context);
            expect($events)->toHaveCount(1);
        });
        expect($events)->toHaveCount(2)->and($events[1]->status)->toBe('committed')
            ->and($events[0]->operationId)->toBe($events[1]->operationId)
            ->and(OperationLog::count())->toBe(1);
    });
});

it('deduplicates by trusted key, actor, profile, event, resource, target, action and record set until pruning', function () {
    observeOperations(function ($events) {
        $admin = auth('brume')->user();
        $ctx = ['operation_id' => 'host-key', 'resource' => 'items', 'scope' => 'archive', 'target' => 'batch', 'record_key' => [1, 2]];
        Brume::log('action', $ctx);
        Brume::log('action', ['record_key' => [2, 1]] + $ctx);
        foreach (['resource' => 'other', 'scope' => 'restore', 'target' => 'row', 'record_key' => [1, 3]] as $key => $value) {
            Brume::log('action', [$key => $value] + $ctx);
        }
        Brume::log('delete', $ctx);
        Brume::log('action', ['user' => null] + $ctx);
        config(['brume.app' => 'other']);
        Brume::log('action', $ctx);
        config(['brume.app' => null]);
        expect($events)->toHaveCount(8)->and($events[0]->actorId)->toBe($admin->id)->and(OperationLog::count())->toBe(8);
        config(['brume.operation_log.retention_days' => 1]);
        OperationLog::where('operation_id', $events[0]->operationId)->update(['created_at' => now()->subDays(2)]);
        expect((new OperationLog)->pruneAll())->toBe(1);
        Brume::log('action', $ctx);
        expect($events)->toHaveCount(9)->and(OperationLog::count())->toBe(8);
    });
});

it('preserves legacy rows across the additive migration and ignores untrusted HTTP ids', function () {
    observeOperations(function ($events, $upgrade) {
        $upgrade->down();
        request()->headers->set('Idempotency-Key', 'user-controlled');
        request()->merge(['operation_id' => 'user-controlled']);
        Brume::log('legacy');
        $upgrade->up();
        Brume::log('legacy');
        expect(OperationLog::count())->toBe(2)->and($events)->toHaveCount(2)
            ->and(OperationLog::whereNull('operation_id')->count())->toBe(2);
    });
});

it('keeps a committed operation when a host listener fails', function () {
    observeOperations(function () {
        Exceptions::fake();
        Event::listen(OperationObserved::class, fn () => throw new RuntimeException('observer failure'));
        Brume::log('custom');
        expect(OperationLog::count())->toBe(1);
        Exceptions::assertReportedCount(1);
    });
});

it('reports a failed batch and interrupted stream once without logging success or exception data', function () {
    observeOperations(function ($events) {
        $a = ObservedItem::create(['name' => 'A']);
        $b = ObservedItem::create(['name' => 'B']);
        $grid = Grid::make(ObservedItem::class)->exportable();
        $grid->column('name')->exportUsing(fn ($name, $item) => $item->id === $b->id ? throw new RuntimeException('private error') : $name);
        $grid->batchActions(Action::make('reject', 'Reject')->handle(function ($items) {
            $items->first()->update(['name' => 'cancelled']);
            throw new RuntimeException('private error');
        }));
        $request = Request::create('/', 'POST', ['target' => 'batch', 'ids' => [$a->id, $b->id]]);
        expect(fn () => (new ActionRunner)->run($grid, $request, 'reject'))->toThrow(RuntimeException::class, 'private error');
        expect($a->fresh()->name)->toBe('A');
        $stream = (new XlsxExporter)->stream($grid, Request::create('/'));
        ob_start();
        try {
            $stream->sendContent();
        } finally {
            ob_end_clean();
        }
        expect(collect($events)->pluck('status')->all())->toBe(['rolled_back', 'failed'])
            ->and(collect($events)->pluck('event')->all())->toBe(['action', 'export'])
            ->and(OperationLog::count())->toBe(0)
            ->and(json_encode($events))->not->toContain('private error', 'cancelled');
    });
});

it('defers a secondary model connection until its actual outer commit or rollback', function () {
    observeOperations(function ($events) {
        config(['database.connections.business' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $db = DB::connection('business');
        Schema::connection('business')->create('observed_items', function ($table) {
            $table->id();
            $table->string('name');
        });
        $form = Form::make(ObservedItem::on('business'))->urls(fn () => ['edit' => '/edit']);
        $form->text('name');
        $save = fn () => (new FormSaver)->save($form, null, Request::create('/', 'POST', ['values' => ['name' => 'item']]));
        $db->beginTransaction();
        $save();
        expect($events)->toHaveCount(0)->and(OperationLog::count())->toBe(0);
        $db->rollBack();
        expect($events[0]->status)->toBe('rolled_back')
            ->and(ObservedItem::on('business')->count())->toBe(0)->and(OperationLog::count())->toBe(0);
        $db->transaction($save);
        expect($events[1]->status)->toBe('committed')
            ->and(ObservedItem::on('business')->count())->toBe(1)->and(OperationLog::count())->toBe(1);
    });
});

it('keeps nested object secrets and transport credentials out of stored logs', function () {
    observeOperations(function () {
        Brume::log('custom', ['changes' => [
            'headers' => (object) ['Authorization' => 'private-header', 'Set-Cookie' => 'private-cookie'],
            'client' => [(object) ['apiKey' => 'private-api-key', 'internal' => (object) ['token' => 'private-token'], 'label' => 'visible']],
        ]]);
        $log = OperationLog::sole();
        expect(json_encode($log->changes))->not->toContain('private-')
            ->and($log->changes['client'][0]['label'])->toBe('visible')
            ->and($log->changes['headers']['Authorization'])->toBe('***');
    });
});

it('counts only validated distinct batch keys even when lookup or visibility fails', function () {
    observeOperations(function ($events) {
        $first = ObservedItem::create(['id' => 123456789, 'name' => 'first']);
        $second = ObservedItem::create(['id' => 234567891, 'name' => 'second']);
        $grid = Grid::make(ObservedItem::class);
        $grid->column('name');
        $grid->batchActions(Action::make('approve', 'Approve')
            ->visible(fn ($row) => $row->name !== 'second')
            ->handle(fn () => null));
        $run = fn ($ids) => (new ActionRunner)->run($grid, Request::create('/', 'POST', [
            'target' => 'batch', 'ids' => $ids,
        ]), 'approve')->getStatusCode();

        $duplicate = [$first->id, '0'.$first->id];
        expect($run([...$duplicate, 345678912]))->toBe(404)
            ->and($run([...$duplicate, $second->id]))->toBe(403)
            ->and($run([...$duplicate, 'invalid']))->toBe(422)
            ->and($run($duplicate))->toBe(200)
            ->and(collect($events)->pluck('status')->all())->toBe(['failed', 'failed', 'failed', 'committed'])
            ->and(collect($events)->pluck('count')->all())->toBe([2, 2, 0, 1])
            ->and(OperationLog::count())->toBe(1);
        foreach ($events as $notice) {
            expect(json_encode(collect($notice)->except('operationId')))->not->toContain('123456789', '234567891', '345678912', 'invalid');
        }
    });
});
