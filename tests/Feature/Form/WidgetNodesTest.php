<?php

use Brume\Form\Form;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Brume\Widgets\Alert;
use Brume\Widgets\Callout;
use Brume\Widgets\Code;
use Brume\Widgets\Markdown;
use Brume\Widgets\Table;
use Illuminate\Http\Request;

function widgetForm(): Form
{
    return Form::make(CellItem::class)->id('wf')->name('Item')->submitTo('post', '/wf');
}

function widgetFormSchema(Form $form): array
{
    return $form->toSchema(Request::create('/'));
}

it('puts a display widget where the layout cursor is, like html()', function () {
    $form = widgetForm();
    $form->widget(Alert::make('Read this first', 'Note')->warning());
    $form->text('customer');
    $form->section('Details', function (Form $f) {
        $f->widget(Callout::make('Optional')->tone('neutral'));
        $f->text('status');
        $f->widget(Markdown::make('**bold**'));
    });
    $form->block(null, fn (Form $f) => $f->widget(Code::make('x = 1')->language('php')));
    $form->fieldset('More', fn (Form $f) => $f->widget(Table::make(['a' => 'A'], [['1']])));
    $form->columns(function (Form $f) {
        $f->column(6, fn (Form $c) => $c->widget(Alert::make('In a column')));
    });

    $nodes = widgetFormSchema($form)['form']['nodes'];

    expect($nodes[0])->toEqual(['type' => 'alert', 'tone' => 'warning', 'title' => 'Note', 'text' => 'Read this first'])
        ->and($nodes[1]['type'])->toBe('field')
        ->and($nodes[2]['children'][0])->toEqual(['type' => 'callout', 'tone' => 'neutral', 'text' => 'Optional'])
        ->and($nodes[2]['children'][2])->toEqual(['type' => 'markdown', 'text' => '**bold**'])
        ->and($nodes[3]['children'][0])->toEqual(['type' => 'code', 'code' => 'x = 1', 'language' => 'php'])
        ->and($nodes[4]['children'][0]['type'])->toBe('table')
        ->and($nodes[5]['columns'][0]['children'][0])->toEqual(['type' => 'alert', 'tone' => 'info', 'text' => 'In a column'])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => widgetFormSchema($form)], 'PageEnvelope'))->toBe([]);
});

it('adds no field and no value for a widget', function () {
    $form = widgetForm();
    $form->widget(Alert::make('x'));
    $form->text('customer');

    expect(array_keys($form->fields()))->toBe(['customer'])
        ->and(array_keys((array) widgetFormSchema($form)['values']))->toBe(['customer']);
});

it('refuses a widget directly in a row or columns, where only fields go', function () {
    expect(fn () => widgetForm()->row(fn (Form $f) => $f->widget(Alert::make('x'))))->toThrow(InvalidArgumentException::class, 'widget')
        ->and(fn () => widgetForm()->columns(fn (Form $f) => $f->widget(Alert::make('x'))))->toThrow(InvalidArgumentException::class, 'widget');
});

it('keeps a widget when the form is cloned', function () {
    $form = widgetForm();
    $form->widget(Alert::make('x'));
    $copy = clone $form;

    expect(widgetFormSchema($copy)['form']['nodes'][0]['type'])->toBe('alert');
});
