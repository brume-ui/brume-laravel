<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class StvRecord extends Model
{
    protected $table = 'cascade_records';

    protected $guarded = [];

    public $timestamps = false;
}

class StvResource extends Resource
{
    public static bool $steps = true;

    protected string $model = StvRecord::class;

    protected string $name = '申請';

    protected function grid(Grid $grid): void
    {
        $grid->column('kind')->primary();
    }

    protected function form(Form $form): void
    {
        if (self::$steps) {
            $form->steps();
        }
        $form->section('基本', function (Form $f) {
            $f->select('kind', '類型')->options(['person' => '個人', 'company' => '企業'])->required();
            $f->text('a_text', '代號')->unique('cascade_records', 'a_text');
            $f->text('b_text', '密碼')->rules('confirmed');
            $f->text('b_text_confirmation', '確認');
        });
        $form->section('公司', function (Form $f) {
            $f->text('c_text', '公司名稱')->required();
        }, null, Conditions::eq(Conditions::root('kind'), 'company'));
        $form->section('聯絡', function (Form $f) {
            $f->repeater('blocks', '聯絡人', fn (Form $row) => $row->text('name', '姓名')->required());
        });
    }
}

beforeEach(function () {
    StvResource::$steps = true;
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('stv', StvResource::class));
    Route::getRoutes()->refreshNameLookups();
});

it('fails only the step own errors, ignoring later steps', function () {
    StvRecord::create(['kind' => 'person', 'a_text' => 'taken']);
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person', 'a_text' => 'taken']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['a_text'])
        ->assertJsonMissingValidationErrors(['blocks', 'c_text']);
    expect(array_keys($this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person', 'a_text' => 'taken']])->json('errors')))->toBe(['a_text']);
});

it('answers 204 for a valid step', function () {
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person', 'a_text' => 'free']])->assertNoContent();
});

it('belongs a repeater row error to its step', function () {
    $response = $this->postJson('/admin/stv/_brume/step', ['step' => 'section-3', 'values' => ['kind' => 'person', 'blocks' => [['_brume' => ['key' => 'a'], 'name' => 'ok'], ['_brume' => ['key' => 'b'], 'name' => '']]]])->assertUnprocessable();
    expect(array_keys($response->json('errors')))->toBe(['blocks.1.name']);
});

it('checks confirmed within the same step', function () {
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person', 'b_text' => 'x', 'b_text_confirmation' => 'x']])->assertNoContent();
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person', 'b_text' => 'x', 'b_text_confirmation' => 'y']])
        ->assertUnprocessable()->assertJsonValidationErrors(['b_text']);
});

it('validates an edit step against the record', function () {
    $record = StvRecord::create(['kind' => 'person', 'a_text' => 'mine']);
    StvRecord::create(['kind' => 'person', 'a_text' => 'other']);
    $this->postJson("/admin/stv/{$record->id}/_brume/step", ['step' => 'section-1', 'values' => ['kind' => 'person', 'a_text' => 'mine']])->assertNoContent();
    $this->postJson("/admin/stv/{$record->id}/_brume/step", ['step' => 'section-1', 'values' => ['kind' => 'person', 'a_text' => 'other']])->assertUnprocessable();
});

it('rejects an unknown or hidden step with the step key', function () {
    foreach ([['nope', ['kind' => 'company']], ['section-2', ['kind' => 'person']]] as [$step, $values]) {
        $this->postJson('/admin/stv/_brume/step', ['step' => $step, 'values' => $values])
            ->assertUnprocessable()
            ->assertJsonPath('errors.step.0', __('brume::form.step_not_found'))
            ->assertJsonPath('errors.step.0', '找不到這個步驟。');
    }
});

it('treats a missing step as not found', function () {
    $this->postJson('/admin/stv/_brume/step', ['values' => []])->assertUnprocessable()->assertJsonPath('errors.step.0', '找不到這個步驟。');
});

it('rejects a non step form', function () {
    StvResource::$steps = false;
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => []])->assertUnprocessable()->assertJsonPath('errors.step.0', '找不到這個步驟。');
});

it('writes nothing', function () {
    DB::enableQueryLog();
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person', 'a_text' => 'free']])->assertNoContent();
    expect(StvRecord::count())->toBe(0)
        ->and(DB::table('brume_operation_logs')->count())->toBe(0)
        ->and(DB::table('brume_uploads')->count())->toBe(0);
    foreach (DB::getQueryLog() as $query) {
        expect($query['query'])->not->toMatch('/^\s*(insert|update|delete)/i');
    }
});

it('maps permissions like the upload routes', function () {
    $this->app['auth']->guard('brume')->logout();
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => []])->assertUnauthorized();

    $record = StvRecord::create(['kind' => 'person']);
    $storeOnly = brumeUserWith(['stv.view', 'stv.create']);
    $this->actingAs($storeOnly, 'brume');
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertNoContent();
    $this->postJson("/admin/stv/{$record->id}/_brume/step", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertForbidden();

    $viewOnly = brumeUserWith(['stv.view']);
    $this->actingAs($viewOnly, 'brume');
    $this->postJson('/admin/stv/_brume/step', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertForbidden();

    $updateOnly = brumeUserWith(['stv.view', 'stv.update']);
    $this->actingAs($updateOnly, 'brume');
    $this->postJson("/admin/stv/{$record->id}/_brume/step", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertNoContent();
});

it('is throttled and flagged as a step route', function () {
    foreach (['step', 'record-step'] as $key) {
        $route = Route::getRoutes()->getByName("brume.stv.$key");
        expect($route->gatherMiddleware())->toContain('throttle:120,1')
            ->and($route->getAction('brume_resource_step'))->toBeTrue()
            ->and($route->getAction('brume_resource_upload'))->toBeFalse();
    }
    expect(Route::getRoutes()->getByName('brume.stv.store')->getAction('brume_resource_step'))->toBeFalse();
});

it('emits stepUrl only for a step form', function () {
    $page = $this->getJson('/admin/stv/create', ['X-Brume-Form' => '1'])->assertOk()->json('page');
    expect($page['stepUrl'])->toBe('/admin/stv/_brume/step');
    $record = StvRecord::create(['kind' => 'person']);
    expect($this->getJson("/admin/stv/{$record->id}/edit", ['X-Brume-Form' => '1'])->json('page.stepUrl'))->toBe("/admin/stv/{$record->id}/_brume/step");
    StvResource::$steps = false;
    expect($this->getJson('/admin/stv/create', ['X-Brume-Form' => '1'])->json('page'))->not->toHaveKey('stepUrl');
});
