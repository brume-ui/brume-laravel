<?php

use Brume\Page\PageContext;
use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Alert;
use Brume\Widgets\Box;
use Brume\Widgets\Button;
use Brume\Widgets\Callout;
use Brume\Widgets\Card;
use Brume\Widgets\Code;
use Brume\Widgets\Component;
use Brume\Widgets\Divider;
use Brume\Widgets\Dropdown;
use Brume\Widgets\Html;
use Brume\Widgets\Markdown;
use Brume\Widgets\Table;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Http\Request;

function widgetNode(object $widget): array
{
    return $widget->toNode(new PageContext(Request::create('/')));
}

/** The node inside a page envelope, validated against the vendored v0 schema. */
function widgetErrors(array $node): array
{
    return JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => ['type' => 'page', 'title' => 'T', 'body' => [$node]]], 'PageEnvelope');
}

it('builds the alert and callout nodes', function () {
    expect(widgetNode(Alert::make('Maintenance tonight', 'Heads up')->danger()->dismissible()))->toEqual([
        'type' => 'alert', 'tone' => 'danger', 'title' => 'Heads up', 'text' => 'Maintenance tonight', 'dismissible' => true,
    ])
        ->and(widgetNode(Alert::make('Plain')))->toEqual(['type' => 'alert', 'tone' => 'info', 'text' => 'Plain'])
        ->and(widgetNode(Alert::make('x')->success()))->toHaveKey('tone', 'success')
        ->and(widgetNode(Alert::make('x')->warning()))->toHaveKey('tone', 'warning')
        ->and(widgetNode(Callout::make('Note', 'Tip')->tone('accent')))->toEqual(['type' => 'callout', 'tone' => 'accent', 'title' => 'Tip', 'text' => 'Note'])
        ->and(widgetErrors(widgetNode(Alert::make('x', 't')->dismissible())))->toBe([])
        ->and(widgetErrors(widgetNode(Callout::make('x')->tone('neutral'))))->toBe([]);
});

it('keeps widget strings as plain text', function () {
    $hostile = '<script>alert(1)</script><img src=x onerror=alert(1)>';

    expect(widgetNode(Alert::make($hostile, $hostile))['text'])->toBe($hostile)
        ->and(widgetNode(Text::make($hostile)->tooltip($hostile)))->toEqual(['type' => 'text', 'text' => $hostile, 'tooltip' => $hostile]);
});

it('builds markdown, code, text, divider and html nodes', function () {
    expect(widgetNode(Markdown::make("# Hi\n\n- a")))->toEqual(['type' => 'markdown', 'text' => "# Hi\n\n- a"])
        ->and(widgetNode(Code::make('echo 1;')->language('php')->lineNumbers()))->toEqual(['type' => 'code', 'code' => 'echo 1;', 'language' => 'php', 'lineNumbers' => true])
        ->and(widgetNode(Code::make('x')))->toEqual(['type' => 'code', 'code' => 'x'])
        ->and(widgetNode(Text::make('hello')))->toEqual(['type' => 'text', 'text' => 'hello'])
        ->and(widgetNode(Divider::make()))->toEqual(['type' => 'divider'])
        ->and(widgetNode(Divider::make('or')))->toEqual(['type' => 'divider', 'label' => 'or'])
        ->and(widgetNode(Html::make('<p>hi</p>')))->toEqual(['type' => 'html', 'html' => '<p>hi</p>']);

    foreach ([Markdown::make('x'), Code::make('x')->language('sql'), Text::make('x')->tooltip('t'), Divider::make('o'), Html::make('<b>x</b>')] as $widget) {
        expect(widgetErrors(widgetNode($widget)))->toBe([]);
    }
});

it('builds the button node', function () {
    expect(widgetNode(Button::make('Docs', 'https://example.com/docs')->newTab()->variant('outline')->tooltip('Open')))->toEqual([
        'type' => 'button', 'label' => 'Docs', 'href' => 'https://example.com/docs', 'newTab' => true, 'variant' => 'outline', 'tooltip' => 'Open',
    ])
        ->and(widgetNode(Button::make('Go', '/admin/x')))->toEqual(['type' => 'button', 'label' => 'Go', 'href' => '/admin/x'])
        ->and(widgetErrors(widgetNode(Button::make('Go', '/admin/x')->variant('danger'))))->toBe([]);
});

it('builds the dropdown node', function () {
    $dropdown = Dropdown::make('More')->icon('plus')->variant('secondary')->tooltip('Tools')
        ->link('Help', '/help', true)
        ->divider()
        ->link('Locked', '/locked')
        ->disabled('Locked');

    expect(widgetNode($dropdown))->toEqual([
        'type' => 'dropdown',
        'trigger' => ['label' => 'More', 'icon' => 'plus', 'variant' => 'secondary', 'tooltip' => 'Tools'],
        'items' => [
            ['type' => 'link', 'label' => 'Help', 'href' => '/help', 'newTab' => true],
            ['type' => 'divider'],
            ['type' => 'link', 'label' => 'Locked', 'href' => '/locked', 'disabled' => true],
        ],
    ])->and(widgetErrors(widgetNode($dropdown)))->toBe([])
        ->and(widgetNode(Dropdown::make('Plain')->link('A', 'https://example.com')))->toEqual([
            'type' => 'dropdown', 'trigger' => ['label' => 'Plain'], 'items' => [['type' => 'link', 'label' => 'A', 'href' => 'https://example.com']],
        ]);
});

it('builds the table node from keyed and positional rows', function () {
    $table = Table::make(['sku' => 'SKU', 'qty' => 'Qty', 'state' => 'State'], [
        ['sku' => 'A-1', 'qty' => 3, 'state' => Table::badge('Paid', 'success')],
        ['B-2', 1.5, Table::link('View', '/orders/2', true)],
    ])->align('qty', 'end')->tooltip('sku', 'Stock keeping unit')->empty('Nothing here')->striped();

    expect(widgetNode($table))->toEqual([
        'type' => 'table',
        'columns' => [
            ['key' => 'sku', 'label' => 'SKU', 'tooltip' => 'Stock keeping unit'],
            ['key' => 'qty', 'label' => 'Qty', 'align' => 'end'],
            ['key' => 'state', 'label' => 'State'],
        ],
        'rows' => [
            ['sku' => 'A-1', 'qty' => '3', 'state' => ['type' => 'badge', 'text' => 'Paid', 'tone' => 'success']],
            ['sku' => 'B-2', 'qty' => '1.5', 'state' => ['type' => 'link', 'text' => 'View', 'href' => '/orders/2', 'newTab' => true]],
        ],
        'empty' => 'Nothing here',
        'striped' => true,
    ])->and(widgetErrors(widgetNode($table)))->toBe([])
        ->and(Table::badge('New'))->toBe(['type' => 'badge', 'text' => 'New', 'tone' => 'neutral'])
        ->and(Table::link('Go', '/x'))->toBe(['type' => 'link', 'text' => 'Go', 'href' => '/x']);
});

it('serialises an empty table', function () {
    $node = widgetNode(Table::make(['a' => 'A'], []));

    expect($node)->toEqual(['type' => 'table', 'columns' => [['key' => 'a', 'label' => 'A']], 'rows' => []])
        ->and(widgetErrors($node))->toBe([]);
});

it('builds tabs of content tabs and link tabs', function () {
    $tabs = Tabs::make('order')
        ->tab('lines', 'Lines', Markdown::make('one'), Text::make('two'))
        ->link('invoice', 'Invoice', '/invoices/9', true)
        ->link('other', 'Other', 'https://example.com/o')
        ->badge('lines', 4)
        ->tooltip('invoice', 'Opens the invoice page');

    expect(widgetNode($tabs))->toEqual([
        'type' => 'tabs', 'key' => 'order',
        'tabs' => [
            ['key' => 'lines', 'label' => 'Lines', 'badge' => 4, 'children' => [['type' => 'markdown', 'text' => 'one'], ['type' => 'text', 'text' => 'two']]],
            ['key' => 'invoice', 'label' => 'Invoice', 'tooltip' => 'Opens the invoice page', 'href' => '/invoices/9', 'active' => true],
            ['key' => 'other', 'label' => 'Other', 'href' => 'https://example.com/o'],
        ],
    ])->and(widgetErrors(widgetNode($tabs)))->toBe([]);
});

it('accepts an all-link tab set', function () {
    $tabs = Tabs::make('nav')->link('a', 'A', '/a', true)->link('b', 'B', '/b');

    expect(widgetErrors(widgetNode($tabs)))->toBe([]);
});

it('builds a card and its box alias', function () {
    $card = Card::make('Orders', Markdown::make('body'))->description('Recent')->tone('accent')->collapsible(true)->flush()
        ->tools(Button::make('Export', '/export'), Dropdown::make('More')->link('Help', '/help'));

    expect(widgetNode($card))->toEqual([
        'type' => 'card', 'title' => 'Orders', 'description' => 'Recent', 'tone' => 'accent', 'collapsible' => true, 'collapsed' => true, 'flush' => true,
        'tools' => [
            ['type' => 'button', 'label' => 'Export', 'href' => '/export'],
            ['type' => 'dropdown', 'trigger' => ['label' => 'More'], 'items' => [['type' => 'link', 'label' => 'Help', 'href' => '/help']]],
        ],
        'children' => [['type' => 'markdown', 'text' => 'body']],
    ])->and(widgetErrors(widgetNode($card)))->toBe([])
        ->and(widgetNode(Card::make()))->toEqual(['type' => 'card', 'children' => []])
        ->and(widgetNode(Card::make('T')->collapsible()))->toEqual(['type' => 'card', 'title' => 'T', 'collapsible' => true, 'children' => []])
        ->and(widgetNode(Box::make('Box', Text::make('x'))))->toBe(['type' => 'card', 'title' => 'Box', 'children' => [['type' => 'text', 'text' => 'x']]])
        ->and(Box::make('x'))->toBeInstanceOf(Card::class);
});

it('gives Alert every tone of the schema through tone()', function (string $tone) {
    $node = widgetNode(Alert::make('Body', 'Title')->tone($tone));

    expect($node)->toEqual(['type' => 'alert', 'tone' => $tone, 'title' => 'Title', 'text' => 'Body'])
        ->and(widgetErrors($node))->toBe([]);
})->with(['neutral', 'accent', 'success', 'warning', 'danger', 'info']);

it('refuses an Alert tone that does not exist, in Traditional Chinese and naming Alert', function () {
    expect(fn () => Alert::make('x')->tone('purple'))->toThrow(InvalidArgumentException::class, 'Alert')
        ->and(thrownMessage(fn () => Alert::make('x')->tone('purple')))->toContain('色調')->toContain('Alert')->toContain('purple');
});

// Declaration errors: Traditional Chinese, naming the widget.

it('refuses a tone that does not exist', function () {
    expect(fn () => Card::make('x')->tone('purple'))->toThrow(InvalidArgumentException::class, 'Card')
        ->and(fn () => Callout::make('x')->tone('purple'))->toThrow(InvalidArgumentException::class, 'Callout')
        ->and(fn () => Table::badge('x', 'purple'))->toThrow(InvalidArgumentException::class, 'Table');
});

it('refuses an unsafe URL in every URL-taking method and names the widget', function (string $url) {
    expect(fn () => Button::make('Go', $url))->toThrow(InvalidArgumentException::class, 'Button')
        ->and(fn () => Dropdown::make('More')->link('x', $url))->toThrow(InvalidArgumentException::class, 'Dropdown')
        ->and(fn () => Tabs::make('t')->link('a', 'A', $url))->toThrow(InvalidArgumentException::class, 'Tabs');
})->with([
    'javascript' => 'javascript:alert(1)',
    'mixed case javascript' => 'JaVaScRiPt:alert(1)',
    'data' => 'data:text/html,hi',
    'protocol relative' => '//evil.example/x',
    'mailto' => 'mailto:a@b.c',
    'relative' => 'orders/1',
    'whitespace' => '/a b',
    'empty' => '',
]);

it('writes declaration errors in Traditional Chinese', function () {
    expect(thrownMessage(fn () => Button::make('Go', 'javascript:alert(1)')))->toContain('網址')->toContain('不允許')->toContain('Button')
        ->and(thrownMessage(fn () => Card::make('x')->tone('purple')))->toContain('色調')->toContain('Card');
});

it('refuses an unknown button variant', function () {
    expect(fn () => Button::make('Go', '/x')->variant('huge'))->toThrow(InvalidArgumentException::class, 'Button')
        ->and(fn () => Dropdown::make('More')->variant('huge'))->toThrow(InvalidArgumentException::class, 'Dropdown');
});

it('refuses empty tabs, duplicate tab keys and unsafe keys', function () {
    expect(fn () => widgetNode(Tabs::make('t')))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => Tabs::make('t')->tab('a', 'A')->tab('a', 'A again'))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => Tabs::make('t')->tab('a', 'A')->link('a', 'A again', '/x'))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => Tabs::make('a=b'))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => Tabs::make('a&b'))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => Tabs::make(''))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => Tabs::make('t')->tab('a b', 'A'))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => widgetNode(Tabs::make('t')->tab('a', 'A')->badge('missing', 1)))->toThrow(InvalidArgumentException::class, 'Tabs')
        ->and(fn () => widgetNode(Tabs::make('t')->tab('a', 'A')->tooltip('missing', 'x')))->toThrow(InvalidArgumentException::class, 'Tabs');
});

it('refuses a ragged table row and unknown columns', function () {
    expect(fn () => Table::make(['a' => 'A', 'b' => 'B'], [['1']]))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['a' => 'A', 'b' => 'B'], [['1', '2', '3']]))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['a' => 'A', 'b' => 'B'], [['a' => '1', 'c' => '2']]))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['a' => 'A'], [['a' => ['type' => 'script']]]))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['A', 'B'], []))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['a' => 'A'], [])->align('zzz', 'end'))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['a' => 'A'], [])->align('a', 'justify'))->toThrow(InvalidArgumentException::class, 'Table')
        ->and(fn () => Table::make(['a' => 'A'], [])->tooltip('zzz', 'x'))->toThrow(InvalidArgumentException::class, 'Table');
});

it('refuses a dropdown disabled() for an item it does not have', function () {
    expect(fn () => widgetNode(Dropdown::make('More')->link('A', '/a')->disabled('B')))->toThrow(InvalidArgumentException::class, 'Dropdown');
});

it('allows only buttons and dropdowns as card tools for now', function () {
    expect(fn () => Card::make('x')->tools(Markdown::make('no')))->toThrow(InvalidArgumentException::class, 'Card');
});

it('places a registered component as a page node', function () {
    $node = widgetNode(Component::make('KpiRow', ['cards' => []]));

    expect($node)->toBe(['type' => 'component', 'name' => 'KpiRow', 'props' => ['cards' => []]])
        ->and(widgetErrors($node))->toBe([])
        ->and(widgetNode(Component::make('Plain')))->toBe(['type' => 'component', 'name' => 'Plain']);
});
