<?php

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\User;
use Brume\Page\Page;
use Brume\Page\PageContext;
use Brume\Page\Row;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Brume\Widgets\Alert;
use Brume\Widgets\Box;
use Brume\Widgets\Card;
use Brume\Widgets\Markdown;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

function pageGrid(): Grid
{
    $grid = Grid::make(User::query()->orderBy('id'))->title('Users')->perPage(5);
    $grid->column('username');

    return $grid;
}

function pageForm(?string $id = null): Form
{
    $form = Form::make(CellItem::class)->name('Item')->submitTo('post', '/items');
    $id !== null && $form->id($id);
    $form->text('customer');

    return $form;
}

function pageEnvelopeErrors(array $page): array
{
    return JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope');
}

it('renders a widgets-only page as an Inertia page envelope', function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->get('/widgets', fn () => Page::make('Widgets')
        ->body(Alert::make('Hello')->warning(), Markdown::make('**bold**')));

    $this->get('/widgets')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('brume/page')
        ->where('envelope.schemaVersion', '0.4.0')
        ->where('envelope.page.type', 'page')
        ->where('envelope.page.title', 'Widgets')
        ->where('envelope.page.body.0.columns.0.children.0.type', 'alert')
        ->where('envelope.page.body.0.columns.0.children.1.text', '**bold**')
        ->missing('envelope.page.grid'));
});

it('validates a full widgets page against the v0 schema', function () {
    $page = Page::make('Everything')->description('d')
        ->body(Alert::make('a'))
        ->row(fn (Row $row) => $row->column(12, Box::make('B', Text::make('x'))->flush()));

    expect(pageEnvelopeErrors($page->toSchema(Request::create('/'))))->toBe([]);
});

it('serialises an embedded grid as a marker node plus page.grid', function () {
    User::query()->create(['username' => 'u1', 'password' => 'x', 'name' => 'N1']);
    $schema = Page::make('Users')->row(fn (Row $row) => $row->column(12, pageGrid()))->toSchema(Request::create('/admin/users'));

    expect($schema['body'][0]['columns'][0]['children'])->toBe([['type' => 'grid']])
        ->and($schema['grid'])->not->toHaveKey('type')
        ->and($schema['grid']['title'])->toBe('Users')
        ->and($schema['grid']['rows'])->toHaveCount(1)
        ->and(pageEnvelopeErrors($schema))->toBe([]);
});

it('lets the grid sit in a card and in a content tab', function () {
    $inCard = Page::make('P')->body(Card::make('Grid', pageGrid()))->toSchema(Request::create('/'));
    $inTab = Page::make('P')->body(Tabs::make('t')->tab('first', 'First', Text::make('x'))->tab('second', 'Second', pageGrid()))->toSchema(Request::create('/'));

    expect($inCard['body'][0]['columns'][0]['children'][0]['children'])->toBe([['type' => 'grid']])
        ->and(pageEnvelopeErrors($inCard))->toBe([])
        ->and($inTab['body'][0]['columns'][0]['children'][0]['tabs'][1]['children'])->toBe([['type' => 'grid']])
        ->and(pageEnvelopeErrors($inTab))->toBe([]);
});

it('refuses a second grid on the page', function () {
    $page = Page::make('P')->body(pageGrid(), Card::make('c', pageGrid()));

    expect(fn () => $page->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class, 'Grid');
});

it('serialises embedded forms as form nodes with the full FormPage', function () {
    $schema = Page::make('P')->row(fn (Row $row) => $row->column(12, Box::make('New', pageForm('one'))))->toSchema(Request::create('/'));
    $node = $schema['body'][0]['columns'][0]['children'][0]['children'][0];

    expect($node['type'])->toBe('form')
        ->and($node['form']['type'])->toBe('form')
        ->and($node['form']['formId'])->toBe('one')
        ->and($node['form']['submit'])->toMatchArray(['method' => 'post', 'url' => '/items'])
        ->and($schema)->not->toHaveKey('grid')
        ->and(pageEnvelopeErrors($schema))->toBe([]);
});

it('allows a single form without an explicit id but needs distinct ids for two or more', function () {
    $request = Request::create('/');

    expect(fn () => Page::make('P')->body(pageForm())->toSchema($request))->not->toThrow(Throwable::class)
        ->and(fn () => Page::make('P')->body(pageForm('a'), pageForm())->toSchema($request))->toThrow(InvalidArgumentException::class, 'id')
        ->and(fn () => Page::make('P')->body(pageForm(), pageForm())->toSchema($request))->toThrow(InvalidArgumentException::class, 'id')
        ->and(fn () => Page::make('P')->body(pageForm('same'), pageForm('same'))->toSchema($request))->toThrow(InvalidArgumentException::class, 'same')
        ->and(pageEnvelopeErrors(Page::make('P')->body(pageForm('a'), pageForm('b'))->toSchema($request)))->toBe([]);
});

it('takes a grid and forms together', function () {
    $schema = Page::make('P')->row(function (Row $row) {
        $row->column(7, pageGrid());
        $row->column(5, Box::make('New', pageForm('new')));
    })->toSchema(Request::create('/'));

    expect($schema['grid']['type'] ?? null)->toBeNull()
        ->and(pageEnvelopeErrors($schema))->toBe([]);
});

it('tracks grid, form ids, modal and fragment places in the page context', function () {
    $context = new PageContext(Request::create('/'));

    expect($context->gridCount())->toBe(0)
        ->and($context->inModal())->toBeFalse()
        ->and($context->inFragment())->toBeFalse()
        ->and($context->rowDepth())->toBe(0);

    $context->withinModal(fn () => expect($context->inModal())->toBeTrue()
        ->and(fn () => $context->node(pageGrid()))->toThrow(InvalidArgumentException::class, 'Modal')
        ->and(fn () => $context->node(pageForm('x')))->toThrow(InvalidArgumentException::class, 'DialogForm'));
    $context->withinFragment(fn () => expect($context->inFragment())->toBeTrue()
        ->and(fn () => $context->node(pageGrid()))->toThrow(InvalidArgumentException::class, 'Grid')
        ->and(fn () => $context->node(pageForm('x')))->toThrow(InvalidArgumentException::class, 'DialogForm'));

    expect($context->inModal())->toBeFalse()->and($context->gridCount())->toBe(0);

    $context->node(pageGrid());
    $context->node(pageForm('x'));

    expect($context->gridCount())->toBe(1)->and($context->formIds())->toBe(['x']);
});

it('keeps a grid in the second content tab next to another tab set', function () {
    $page = Page::make('P')->body(
        Tabs::make('main')->tab('a', 'A', Text::make('x'))->tab('b', 'B', pageGrid()),
        Tabs::make('side')->tab('a', 'A', Text::make('y')),
    );

    expect(pageEnvelopeErrors($page->toSchema(Request::create('/'))))->toBe([]);
});
