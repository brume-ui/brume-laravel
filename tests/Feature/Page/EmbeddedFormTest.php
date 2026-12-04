<?php

use Brume\Form\Form;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Options\OptionContext;
use Brume\Options\OptionSource;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Box;
use Brume\Widgets\DialogForm;
use Brume\Widgets\Modal;
use Brume\Widgets\Text;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Order;

/** The page form's submit target: an ordinary Resource, so FormSaver, validation and URLs are the real ones. */
class EmbeddedOrderResource extends Resource
{
    protected string $model = Order::class;

    protected string $name = '訂單';

    public static bool $redirects = false;

    protected function grid(Grid $grid): void
    {
        $grid->column('number')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('number')->required();
        $form->text('customer')->required();
        $form->number('amount')->default(1);
        $form->hidden('status')->default('pending');
        $form->hidden('category')->default('general');
        if (static::$redirects) {
            $form->saved(fn () => Feedback::make()->redirect('/admin/dash'));
        }
    }
}

/** The form a page embeds: submits to the Resource's store route, its own ids and URLs. */
function embeddedOrderForm(?string $id = 'new-order'): Form
{
    $form = Form::make(Order::class)->name('訂單')
        ->submitTo('post', '/admin/embedded-orders')
        ->optionsUrl('/admin/embedded-orders/_brume/options')
        ->uploadUrl('/admin/embedded-orders/_brume/upload')
        ->urls(fn (Order $order) => ['list' => '/admin/embedded-orders', 'edit' => '/admin/embedded-orders/'.$order->getKey().'/edit', 'create' => '/admin/embedded-orders/create']);
    $id !== null && $form->id($id);
    $form->text('number')->required();
    $form->text('customer')->required();

    return $form;
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    EmbeddedOrderResource::$redirects = false;
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(function () {
        Route::brumeResource('embedded-orders', EmbeddedOrderResource::class);
        // The host page and the form's own route sit on different URLs.
        Route::get('dash', fn () => Page::make('Dash')->row(fn (Row $row) => $row->column(12, Box::make('New order', embeddedOrderForm()))));
        Route::get('dash-form', fn () => embeddedOrderForm());
    });
    Route::getRoutes()->refreshNameLookups();
});

it('embeds the form schema its own route answers with X-Brume-Form', function () {
    $embedded = $this->get('/admin/dash')->assertOk()->viewData('page')['props']['envelope']['page']['body'][0]['columns'][0]['children'][0]['children'][0];
    $own = $this->getJson('/admin/dash-form', ['X-Brume-Form' => '1'])->assertOk()->json('page');

    expect($embedded['type'])->toBe('form')
        ->and($embedded['form'])->toBe($own)
        ->and($embedded['form']['submit']['url'])->toBe('/admin/embedded-orders');
});

it('embeds a form with a different id on the same pages as a second form', function () {
    $schema = Page::make('Two')->body(embeddedOrderForm('first'), embeddedOrderForm('second'))->toSchema(request());

    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $schema], 'PageEnvelope'))->toBe([])
        ->and(array_column(array_column($schema['body'][0]['columns'][0]['children'], 'form'), 'formId'))->toBe(['first', 'second']);
});

it('keeps the upload and option URLs of the form itself, not the host page', function () {
    $form = $this->get('/admin/dash')->viewData('page')['props']['envelope']['page']['body'][0]['columns'][0]['children'][0]['children'][0]['form'];

    expect($form['uploadUrl'])->toBe('/admin/embedded-orders/_brume/upload')
        ->and(json_encode($form))->not->toContain('/admin/dash');

    $remote = Form::make(Order::class)->name('訂單')->id('remote')->submitTo('post', '/admin/embedded-orders')
        ->optionsUrl('/admin/embedded-orders/_brume/options');
    $remote->select('customer')->remote(OptionSource::make(fn (OptionContext $c) => Order::query())->label('customer'));
    $schema = Page::make('P')->body($remote)->toSchema(request());
    $field = $schema['body'][0]['columns'][0]['children'][0]['form']['form']['nodes'][0]['field'];

    expect($field['remote']['url'])->toStartWith('/admin/embedded-orders/_brume/options')
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $schema], 'PageEnvelope'))->toBe([]);
});

it('answers an invalid then a valid post to the submit URL with the JSON shapes the modal path uses', function () {
    $invalid = $this->postJson('/admin/embedded-orders', ['values' => ['number' => '', 'customer' => ''], 'after' => 'list'])->assertUnprocessable();

    expect(JsonSchema::errors($invalid->json(), 'ErrorResponse'))->toBe([])
        ->and($invalid->json('errors'))->toHaveKeys(['number', 'customer'])
        ->and($invalid->headers->has('Location'))->toBeFalse();

    $saved = $this->postJson('/admin/embedded-orders', ['values' => ['number' => 'EMB1', 'customer' => 'Ada', 'amount' => 1], 'after' => 'list'])->assertOk();

    expect(JsonSchema::errors($saved->json(), 'FormSubmitResponse'))->toBe([])
        ->and($saved->json('id'))->not->toBeNull()
        ->and($saved->json('urls.edit'))->toBe('/admin/embedded-orders/'.$saved->json('id').'/edit')
        ->and($saved->json('feedback'))->toHaveKey('toast')
        ->and(Order::query()->where('number', 'EMB1')->exists())->toBeTrue();
});

it('never turns the declared after into a redirect: no feedback.redirect, no 3xx, for every after value', function (string $after) {
    $saved = $this->postJson('/admin/embedded-orders', ['values' => ['number' => 'A-'.$after, 'customer' => 'Ada', 'amount' => 1], 'after' => $after])->assertOk();

    expect($saved->json('feedback'))->not->toHaveKey('redirect')
        ->and($saved->headers->has('Location'))->toBeFalse()
        ->and($saved->json())->not->toHaveKey('cancelled');
})->with(['list', 'edit', 'create']);

it('redirects only when the form itself says so in a saved hook', function () {
    EmbeddedOrderResource::$redirects = true;

    $saved = $this->postJson('/admin/embedded-orders', ['values' => ['number' => 'RED1', 'customer' => 'Ada', 'amount' => 1], 'after' => 'list'])->assertOk();

    expect($saved->json('feedback.redirect'))->toBe('/admin/dash')
        ->and(JsonSchema::errors($saved->json(), 'FormSubmitResponse'))->toBe([]);
});

it('refuses a form in a modal and two forms without distinct ids, pointing to DialogForm and Form::id()', function () {
    $request = request();

    expect(thrownMessage(fn () => Page::make('P')->body(Modal::make('Open', 'T')->body(embeddedOrderForm()))->toSchema($request)))->toContain('DialogForm')
        ->and(thrownMessage(fn () => Page::make('P')->body(embeddedOrderForm('a'), Text::make('x'), embeddedOrderForm(null))->toSchema($request)))->toContain('Form::id()')
        ->and(thrownMessage(fn () => Page::make('P')->body(embeddedOrderForm('same'), embeddedOrderForm('same'))->toSchema($request)))->toContain('same')
        ->and(fn () => Page::make('P')->body(DialogForm::make('Add', '/admin/embedded-orders/create'), embeddedOrderForm())->toSchema($request))->not->toThrow(Throwable::class);
});

it('emits followAfter only when the embedded form declared after() explicitly', function () {
    $plain = Page::make('P')->body(embeddedOrderForm('plain'))->toSchema(request());
    $declared = Page::make('P')->body(embeddedOrderForm('declared')->after(['list', 'edit'], 'edit'))->toSchema(request());
    $node = fn (array $schema) => $schema['body'][0]['columns'][0]['children'][0];

    expect($node($plain))->not->toHaveKey('followAfter')
        ->and($node($declared)['followAfter'])->toBeTrue()
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $plain], 'PageEnvelope'))->toBe([])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $declared], 'PageEnvelope'))->toBe([]);
});
