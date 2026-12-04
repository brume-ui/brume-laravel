<?php

use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Button;
use Brume\Widgets\Dropdown;
use Brume\Widgets\Table;
use Brume\Widgets\Tabs;
use Illuminate\Support\Facades\Exceptions;

function tableErrors(array $node): array
{
    return JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => ['type' => 'page', 'title' => 'T', 'body' => [$node]]], 'PageEnvelope');
}

// Table link cells are often record data: they only throw in local.

it('throws for a bad Table link URL in the local environment', function (string $url) {
    app()->detectEnvironment(fn () => 'local');

    expect(thrownMessage(fn () => Table::link('x', $url)))->toContain('Table')->toContain('網址')
        ->and(thrownMessage(fn () => Table::make(['a' => 'A'], [[['type' => 'link', 'text' => 'x', 'href' => $url]]])))->toContain('Table');
})->with(['javascript:alert(1)', '//evil.example/x', 'orders/1']);

it('reports a bad Table link URL once and renders a plain text cell outside local', function () {
    Table::forgetReportedLinks();
    Exceptions::fake();

    $table = Table::make(['name' => 'Name', 'link' => 'Link'], [
        ['A', Table::link('first', 'javascript:alert(1)')],
        ['B', Table::link('second', 'javascript:alert(1)')],
        ['C', ['type' => 'link', 'text' => 'third', 'href' => 'data:text/html,hi']],
        ['D', Table::link('ok', '/orders/4')],
    ]);

    expect($table->node()['rows'])->toBe([
        ['name' => 'A', 'link' => 'first'],
        ['name' => 'B', 'link' => 'second'],
        ['name' => 'C', 'link' => 'third'],
        ['name' => 'D', 'link' => ['type' => 'link', 'text' => 'ok', 'href' => '/orders/4']],
    ])
        ->and(tableErrors($table->node()))->toBe([]);
    // One report per distinct bad URL, not one per cell.
    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (InvalidArgumentException $e) => str_contains($e->getMessage(), 'javascript:alert(1)'));
});

it('still throws for every other bad URL in any environment', function () {
    Exceptions::fake();

    expect(fn () => Button::make('Go', 'javascript:alert(1)'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Dropdown::make('More')->link('x', '//evil.example'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Tabs::make('t')->link('a', 'A', 'data:text/html,hi'))->toThrow(InvalidArgumentException::class);
    Exceptions::assertNothingReported();
});

it('keeps reporting new bad link URLs after the report cache is full', function () {
    Table::forgetReportedLinks();
    Exceptions::fake();

    foreach (range(1, 150) as $i) {
        Table::link('x', "javascript:bad({$i})");
    }
    // The same URL twice in a row is still reported once.
    Table::link('x', 'javascript:bad(150)');

    Exceptions::assertReportedCount(150);
});
