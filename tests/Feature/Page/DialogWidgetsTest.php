<?php

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Models\User;
use Brume\Page\Page;
use Brume\Page\PageContext;
use Brume\Page\Row;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Brume\Widgets\Button;
use Brume\Widgets\Card;
use Brume\Widgets\DialogForm;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Fragment;
use Brume\Widgets\Modal;
use Brume\Widgets\Table;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Http\Request;

function dialogNode(object $widget, ?PageContext $context = null): array
{
    return $widget->toNode($context ?? new PageContext(Request::create('/')));
}

function dialogErrors(array $node): array
{
    return JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => ['type' => 'page', 'title' => 'T', 'body' => [$node]]], 'PageEnvelope');
}

function dialogGrid(): Grid
{
    $grid = Grid::make(User::query())->title('Users');
    $grid->column('username');

    return $grid;
}

function dialogForm(): Form
{
    return Form::make(CellItem::class)->name('Item')->submitTo('post', '/items')->id('f');
}

it('builds the modal node, static or lazy', function () {
    $static = Modal::make('Open', 'Details')->icon('info')->variant('outline')->tooltip('More')->size('lg')->body(Text::make('hello'));
    $lazy = Modal::make('Open', 'Details')->lazy('/fragments/details');

    expect(dialogNode($static))->toBe([
        'type' => 'modal',
        'trigger' => ['label' => 'Open', 'icon' => 'info', 'variant' => 'outline', 'tooltip' => 'More'],
        'title' => 'Details',
        'size' => 'lg',
        'children' => [['type' => 'text', 'text' => 'hello']],
    ])
        ->and(dialogNode($lazy))->toBe(['type' => 'modal', 'trigger' => ['label' => 'Open'], 'title' => 'Details', 'lazyUrl' => '/fragments/details'])
        ->and(dialogErrors(dialogNode($static)))->toBe([])
        ->and(dialogErrors(dialogNode($lazy)))->toBe([]);
});

it('builds the dialog form and dialog table nodes', function () {
    $form = DialogForm::make('Add', '/admin/items/create')->variant('primary')->size('sm');
    $table = DialogTable::make('History', 'Order history', '/fragments/history?x=1')->icon('clock')->tooltip('Past orders');

    expect(dialogNode($form))->toBe(['type' => 'dialogForm', 'trigger' => ['label' => 'Add', 'variant' => 'primary'], 'url' => '/admin/items/create', 'size' => 'sm'])
        ->and(dialogNode($table))->toBe(['type' => 'dialogTable', 'trigger' => ['label' => 'History', 'icon' => 'clock', 'tooltip' => 'Past orders'], 'title' => 'Order history', 'url' => '/fragments/history?x=1'])
        ->and(dialogErrors(dialogNode($form)))->toBe([])
        ->and(dialogErrors(dialogNode($table)))->toBe([]);
});

it('accepts the three dialog widgets as card tools', function () {
    $card = Card::make('C')->tools(
        Button::make('Go', '/x'),
        Modal::make('Open', 'T')->body(Text::make('x')),
        DialogForm::make('Add', '/f'),
        DialogTable::make('Hist', 'H', '/t'),
    );
    $node = dialogNode($card);

    expect(array_column($node['tools'], 'type'))->toBe(['button', 'modal', 'dialogForm', 'dialogTable'])
        ->and(dialogErrors($node))->toBe([]);
});

it('refuses a URL the renderer would not follow in every dialog widget, naming it in Traditional Chinese', function (string $url) {
    expect(thrownMessage(fn () => Modal::make('Open', 'T')->lazy($url)))->toContain('Modal')->toContain('網址')
        ->and(thrownMessage(fn () => DialogForm::make('Add', $url)))->toContain('DialogForm')->toContain('網址')
        ->and(thrownMessage(fn () => DialogTable::make('Hist', 'H', $url)))->toContain('DialogTable')->toContain('網址');
})->with(['javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,hi', '//evil.example/x', 'mailto:a@b.c', 'orders/1', '/a b', '']);

it('takes only a root-relative path on this site in the three fetching widgets', function (string $url) {
    expect(thrownMessage(fn () => Modal::make('Open', 'T')->lazy($url)))->toContain('Modal')->toContain('本站')->toContain('路徑')
        ->and(thrownMessage(fn () => DialogForm::make('Add', $url)))->toContain('DialogForm')->toContain('本站')->toContain('路徑')
        ->and(thrownMessage(fn () => DialogTable::make('Hist', 'H', $url)))->toContain('DialogTable')->toContain('本站')->toContain('路徑');
})->with(['https://example.test/x', 'http://example.test/x', '//host/x', 'javascript:alert(1)', 'x/y', '', '/a\\b', "/a\nb", '/\\evil.example']);

it('accepts a path with a query string in the three fetching widgets', function () {
    expect(dialogNode(Modal::make('Open', 'T')->lazy('/admin/x?y=1')))->toHaveKey('lazyUrl', '/admin/x?y=1')
        ->and(dialogNode(DialogForm::make('Add', '/admin/x?y=1')))->toHaveKey('url', '/admin/x?y=1')
        ->and(dialogNode(DialogTable::make('Hist', 'H', '/admin/x?y=1')))->toHaveKey('url', '/admin/x?y=1');
});

it('needs exactly one of body and lazy', function () {
    expect(thrownMessage(fn () => dialogNode(Modal::make('Open', 'T'))))->toContain('Modal')->toContain('body()')
        ->and(thrownMessage(fn () => Modal::make('Open', 'T')->body(Text::make('x'))->lazy('/x')))->toContain('lazy()')
        ->and(thrownMessage(fn () => Modal::make('Open', 'T')->lazy('/x')->body(Text::make('x'))))->toContain('body()');
});

it('refuses an unknown size or variant', function () {
    expect(thrownMessage(fn () => Modal::make('Open', 'T')->size('xl')))->toContain('尺寸')->toContain('Modal')
        ->and(thrownMessage(fn () => DialogForm::make('Add', '/f')->variant('huge')))->toContain('DialogForm')
        ->and(thrownMessage(fn () => DialogTable::make('H', 'T', '/t')->size('')))->toContain('DialogTable');
});

it('refuses a grid or form in a modal body, through a real Modal', function () {
    $request = Request::create('/');

    expect(thrownMessage(fn () => Page::make('P')->body(Modal::make('Open', 'T')->body(dialogGrid()))->toSchema($request)))->toContain('Modal')->toContain('Grid')
        ->and(thrownMessage(fn () => Page::make('P')->body(Modal::make('Open', 'T')->body(dialogForm()))->toSchema($request)))->toContain('DialogForm')
        ->and(thrownMessage(fn () => Page::make('P')->body(Card::make('c')->tools(Modal::make('Open', 'T')->body(Card::make('in', dialogGrid()))))->toSchema($request)))->toContain('Grid')
        ->and(thrownMessage(fn () => Page::make('P')->body(Tabs::make('t')->tab('a', 'A', Modal::make('Open', 'T')->body(Row::make()->column(12, dialogForm()))))->toSchema($request)))->toContain('DialogForm');
});

it('keeps the grid allowed beside a modal and the modal state does not leak', function () {
    $schema = Page::make('P')->body(Modal::make('Open', 'T')->body(Text::make('x')), dialogGrid())->toSchema(Request::create('/'));

    expect($schema['body'][0]['columns'][0]['children'][1])->toBe(['type' => 'grid'])
        ->and($schema)->toHaveKey('grid');
});

it('allows a lazy modal inside a static modal outside fragments', function () {
    $node = dialogNode(Modal::make('Outer', 'O')->body(Modal::make('Inner', 'I')->lazy('/fragments/inner')));

    expect($node['children'][0]['lazyUrl'])->toBe('/fragments/inner')
        ->and(dialogErrors($node))->toBe([]);
});

it('forbids grid, form, lazy modal and dialog table in a fragment, also as a card tool', function () {
    $header = ['HTTP_X_BRUME_FRAGMENT' => '1'];
    $answer = fn (Fragment $fragment) => fn () => $fragment->toResponse(Request::create('/', 'GET', server: $header));

    expect(thrownMessage($answer(Fragment::make(dialogGrid()))))->toContain('Grid')
        ->and(thrownMessage($answer(Fragment::make(dialogForm()))))->toContain('DialogForm')
        ->and(thrownMessage($answer(Fragment::make(Modal::make('o', 't')->lazy('/x')))))->toContain('延遲')
        ->and(thrownMessage($answer(Fragment::make(DialogTable::make('h', 't', '/x')))))->toContain('DialogTable')
        ->and(thrownMessage($answer(Fragment::make(Card::make('c')->tools(Modal::make('o', 't')->lazy('/x'))))))->toContain('延遲')
        ->and(thrownMessage($answer(Fragment::make(Card::make('c')->tools(DialogTable::make('h', 't', '/x'))))))->toContain('DialogTable')
        ->and(thrownMessage($answer(Fragment::make(Card::make('c', dialogGrid())))))->toContain('Grid')
        ->and(thrownMessage($answer(Fragment::make(Modal::make('o', 't')->body(Modal::make('i', 't')->lazy('/x'))))))->toContain('延遲');
});

it('allows a static modal and a dialog form in a fragment', function () {
    $response = Fragment::make(Modal::make('o', 't')->body(Text::make('x')), DialogForm::make('Add', '/f'), Card::make('c')->tools(DialogForm::make('a', '/g')))
        ->toResponse(Request::create('/', 'GET', server: ['HTTP_X_BRUME_FRAGMENT' => '1']));

    expect(array_column($response->getData(true)['nodes'], 'type'))->toBe(['modal', 'dialogForm', 'card']);
});

it('declares a table page and refuses a page below 1', function () {
    expect(Table::make(['a' => 'A'], [['x']])->page(2, true))->toBeInstanceOf(Table::class)
        ->and(thrownMessage(fn () => Table::make(['a' => 'A'], [])->page(0, false)))->toContain('Table')
        ->and(thrownMessage(fn () => Fragment::make()->paginate(0, false)))->toContain('Fragment')
        // paging is not part of the table node itself
        ->and(Table::make(['a' => 'A'], [['x']])->page(2, true)->node())->not->toHaveKeys(['page', 'hasMore']);
});
