<?php

use Brume\Page\Column;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Alert;
use Brume\Widgets\Card;
use Brume\Widgets\Markdown;
use Brume\Widgets\Tabs;
use Brume\Widgets\Text;
use Illuminate\Http\Request;

function pageSchema(Page $page): array
{
    return $page->toSchema(Request::create('/'));
}

function pageErrors(array $page): array
{
    return JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope');
}

it('lays widgets out in rows and columns', function () {
    $page = Page::make('Overview')->description('All in one place')
        ->row(function (Row $row) {
            $row->column(8, Markdown::make('left'), Text::make('more'));
            $row->column(4, fn (Column $column) => $column->add(Alert::make('right')));
        });

    expect(pageSchema($page))->toEqual([
        'type' => 'page', 'title' => 'Overview', 'description' => 'All in one place',
        'body' => [[
            'type' => 'row',
            'columns' => [
                ['width' => 8, 'children' => [['type' => 'markdown', 'text' => 'left'], ['type' => 'text', 'text' => 'more']]],
                ['width' => 4, 'children' => [['type' => 'alert', 'tone' => 'info', 'text' => 'right']]],
            ],
        ]],
    ])->and(pageErrors(pageSchema($page)))->toBe([]);
});

it('puts body() nodes in one full-width column and appends rows in order', function () {
    $page = Page::make('P')->body(Markdown::make('a'), Text::make('b'))->row(fn (Row $row) => $row->column(6, Text::make('c')));

    expect(pageSchema($page)['body'])->toEqual([
        ['type' => 'row', 'columns' => [['width' => 12, 'children' => [['type' => 'markdown', 'text' => 'a'], ['type' => 'text', 'text' => 'b']]]]],
        ['type' => 'row', 'columns' => [['width' => 6, 'children' => [['type' => 'text', 'text' => 'c']]]]],
    ]);
});

it('accepts a prebuilt row and an empty page', function () {
    $row = (new Row)->column(12, Text::make('x'));

    expect(pageSchema(Page::make('P')->row($row))['body'])->toHaveCount(1)
        ->and(pageSchema(Page::make('Empty')))->toBe(['type' => 'page', 'title' => 'Empty', 'body' => []])
        ->and(pageErrors(pageSchema(Page::make('Empty'))))->toBe([]);
});

it('nests rows inside columns and cards four deep', function () {
    $nest = function (int $depth) use (&$nest): Closure {
        return fn (Row $row) => $row->column(12, $depth > 1 ? fn (Column $column) => $column->row($nest($depth - 1)) : Text::make('leaf'));
    };

    expect(pageErrors(pageSchema(Page::make('P')->row($nest(4)))))->toBe([])
        ->and(fn () => pageSchema(Page::make('P')->row($nest(5))))->toThrow(InvalidArgumentException::class, '4');
});

it('counts rows nested through cards and tabs towards the depth limit', function () {
    $deep = Page::make('P')->row(fn (Row $r1) => $r1->column(12, Card::make('c', (new Row)->column(12,
        Tabs::make('t')->tab('a', 'A', (new Row)->column(12, (new Row)->column(12, (new Row)->column(12, Text::make('x')))))))));

    expect(fn () => pageSchema($deep))->toThrow(InvalidArgumentException::class, '4');
});

it('refuses column widths outside 1 to 12', function () {
    expect(fn () => (new Row)->column(0, Text::make('x')))->toThrow(InvalidArgumentException::class, '1')
        ->and(fn () => (new Row)->column(13, Text::make('x')))->toThrow(InvalidArgumentException::class, '12')
        ->and(fn () => Page::make('P')->row(fn (Row $row) => $row->column(13, Text::make('x'))))->toThrow(InvalidArgumentException::class);
});

it('refuses a row without columns and more than twelve columns', function () {
    expect(fn () => pageSchema(Page::make('P')->row(fn (Row $row) => null)))->toThrow(InvalidArgumentException::class, 'Row')
        ->and(function () {
            $row = new Row;
            foreach (range(1, 13) as $i) {
                $row->column(1, Text::make((string) $i));
            }
        })->toThrow(InvalidArgumentException::class, 'Row');
});

it('refuses a duplicate tabs key on the page', function () {
    $page = Page::make('P')->body(Tabs::make('same')->tab('a', 'A'), Tabs::make('same')->tab('a', 'A'));

    expect(fn () => pageSchema($page))->toThrow(InvalidArgumentException::class, 'Tabs');
});

it('writes layout errors in Traditional Chinese', function () {
    try {
        (new Row)->column(13, Text::make('x'));
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('欄寬');
    }
});
