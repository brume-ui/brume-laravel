<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Workbench\App\Http\Controllers\OrderController;

class StpRecord extends Model
{
    protected $table = 'cascade_records';

    protected $guarded = [];

    public $timestamps = false;
}

class StpResource extends Resource
{
    public static ?Closure $declare = null;

    protected string $model = StpRecord::class;

    protected string $name = '申請';

    protected function grid(Grid $grid): void
    {
        $grid->column('kind')->primary();
    }

    protected function form(Form $form): void
    {
        (self::$declare)($form);
    }
}

function stpCompany(): Conditions
{
    return Conditions::eq(Conditions::root('kind'), 'company');
}

function stpDeclare(Form $form, bool $drafts = true): void
{
    $form->steps($drafts);
    $form->section('基本', function (Form $f) {
        $f->select('kind', '類型')->options(['person' => '個人', 'company' => '企業'])->required();
    });
    $form->section('公司資料', function (Form $f) {
        $f->text('a_text', '公司名稱')->required();
        $f->text('b_text', '統編')->showWhen(Conditions::empty(Conditions::root('c_text')));
    }, '只有企業需要', stpCompany());
    $form->section('備註', function (Form $f) {
        $f->text('c_text', '備註');
    });
}

function stpForm(): Form
{
    return Form::make(StpRecord::class)->id('stp')->name('申請')->markResourceForm()->submitTo('post', '/stp');
}

function stpSchema(Form $form): array
{
    return $form->toSchema(Request::create('/'));
}

function stpAssertValid(Form $form): void
{
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => stpSchema($form)], 'PageEnvelope'))->toBe([]);
}

function stpRaw(int $id, string $column): mixed
{
    return DB::table('cascade_records')->where('id', $id)->value($column);
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('steps', StpResource::class));
    Route::getRoutes()->refreshNameLookups();
});

it('emits sections steps and drafts, and drafts false when turned off', function () {
    $form = stpForm();
    stpDeclare($form);
    expect(stpSchema($form)['form'])->toMatchArray(['sections' => 'steps', 'drafts' => true]);
    stpAssertValid($form);

    $off = stpForm();
    stpDeclare($off, drafts: false);
    expect(stpSchema($off)['form'])->toMatchArray(['sections' => 'steps', 'drafts' => false]);
    expect($off->draftsEnabled())->toBeFalse()->and($form->draftsEnabled())->toBeTrue()->and($form->hasSteps())->toBeTrue();
    stpAssertValid($off);
});

it('emits the section condition and gives every field in the section all(section, own)', function () {
    $form = stpForm();
    stpDeclare($form);
    $nodes = stpSchema($form)['form']['nodes'];
    $section = ['op' => 'eq', 'field' => ['scope' => 'root', 'path' => 'kind'], 'value' => 'company'];
    expect($nodes[0])->not->toHaveKey('showWhen')
        ->and($nodes[1]['showWhen'])->toBe($section)
        ->and($nodes[1]['children'][0]['field']['showWhen'])->toBe($section)
        ->and($nodes[1]['children'][1]['field']['showWhen'])->toBe(['op' => 'all', 'conditions' => [$section, ['op' => 'empty', 'field' => ['scope' => 'root', 'path' => 'c_text']]]])
        ->and($nodes[2])->not->toHaveKey('showWhen');
});

it('lists the step keys, their root fields and evaluates the section condition', function () {
    $form = stpForm();
    stpDeclare($form);
    expect($form->stepKeys())->toBe(['section-1', 'section-2', 'section-3'])
        ->and($form->stepFields('section-2'))->toBe(['a_text', 'b_text'])
        ->and($form->stepFields('nope'))->toBe([])
        ->and($form->stepVisible('section-1', []))->toBeTrue()
        ->and($form->stepVisible('section-2', ['kind' => 'company']))->toBeTrue()
        ->and($form->stepVisible('section-2', ['kind' => 'person']))->toBeFalse()
        ->and($form->stepVisible('nope', ['kind' => 'company']))->toBeFalse();
});

it('does not validate a hidden step and keeps its stored values on update', function () {
    StpResource::$declare = stpDeclare(...);
    $record = StpRecord::create(['kind' => 'company', 'a_text' => 'Acme', 'b_text' => '123']);
    $url = "/admin/steps/{$record->id}";

    // 企業 -> 個人: the hidden step's keys are absent from the request, nothing is required, nothing is overwritten.
    $this->putJson($url, ['values' => ['kind' => 'person', 'c_text' => 'n']])->assertOk();
    expect(stpRaw($record->id, 'kind'))->toBe('person')
        ->and(stpRaw($record->id, 'c_text'))->toBe('n')
        ->and(stpRaw($record->id, 'a_text'))->toBe('Acme')
        ->and(stpRaw($record->id, 'b_text'))->toBe('123');

    // Even forged hidden values are ignored.
    $this->putJson($url, ['values' => ['kind' => 'person', 'a_text' => 'forged']])->assertOk();
    expect(stpRaw($record->id, 'a_text'))->toBe('Acme');

    // Back to 企業: the step is visible again and required.
    $this->putJson($url, ['values' => ['kind' => 'company', 'a_text' => '']])->assertUnprocessable()->assertJsonValidationErrors(['a_text']);
    $this->putJson($url, ['values' => ['kind' => 'company', 'a_text' => 'New']])->assertOk();
    expect(stpRaw($record->id, 'a_text'))->toBe('New');

    // Create: a person never needs the company step.
    $this->postJson('/admin/steps', ['values' => ['kind' => 'person']])->assertOk();
});

it('resolves presentation to page and the list reports it', function () {
    $form = stpForm();
    stpDeclare($form);
    expect($form->resolvedPresentation())->toBe('page')->and(stpSchema($form)['presentation'])->toBe('page');

    StpResource::$declare = stpDeclare(...);
    $page = $this->get('/admin/steps')->assertOk()->viewData('page')['props']['envelope']['page'];
    expect($page['resource']['presentation'])->toBe('page');
});

it('rejects steps() with tabs() either way round', function () {
    expect(fn () => stpForm()->steps()->tabs())->toThrow(LogicException::class, '表單「申請」不能同時使用 steps() 與 tabs()：分步表單與分頁表單只能擇一。')
        ->and(fn () => stpForm()->tabs()->steps())->toThrow(LogicException::class, '表單「申請」不能同時使用 steps() 與 tabs()：分步表單與分頁表單只能擇一。');
});

it('rejects a top-level node that is not a section', function () {
    $form = stpForm()->steps();
    $form->section('基本', fn (Form $f) => $f->text('a_text'));
    $form->text('c_text');
    $message = '表單「申請」的 steps() 只能放 section()：最外層不能有其他欄位或元件，請把它們放進某一個步驟。';
    expect(fn () => stpSchema($form))->toThrow(LogicException::class, $message)
        ->and(fn () => $form->stepKeys())->toThrow(LogicException::class, $message)
        ->and(fn () => $form->resolvedPresentation())->toThrow(LogicException::class, $message);
});

it('rejects steps() on a form that is not a resource form', function () {
    expect(fn () => Form::make(StpRecord::class)->name('快速新增')->steps())
        ->toThrow(LogicException::class, '表單「快速新增」不能使用 steps()：只有資源的新增與編輯表單才能分步，頁面表單、快速新增與動作表單都不行。');
});

it('rejects presentation modal with steps()', function () {
    $message = '表單「申請」不能同時使用 steps() 與 presentation(\'modal\')：分步表單一律以整頁呈現。';
    expect(fn () => stpForm()->steps()->presentation('modal'))->toThrow(LogicException::class, $message)
        ->and(fn () => stpForm()->presentation('modal')->steps())->toThrow(LogicException::class, $message);
});

it('leaves a form without steps byte-identical', function () {
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->group(fn () => Route::brumeResource('orders', OrderController::class)->names('brume.orders'));
    $response = $this->getJson('/admin/orders/create', ['X-Brume-Form' => '1'])->assertOk();
    expect($response->getContent())->toBe(file_get_contents(__DIR__.'/../../fixtures/forms/orders-create.json'));
});
