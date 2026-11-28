<?php

use Brume\Form\FieldsetNode;
use Brume\Form\Form;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Http\Request;

function fsForm(): Form
{
    return Form::make(CellItem::class)->id('fs')->name('Item')->submitTo('post', '/fs');
}

function fsNodes(Form $form): array
{
    return $form->toSchema(Request::create('/'))['form']['nodes'];
}

it('serializes a fieldset with a title, a numbered key and its children', function () {
    $form = fsForm();
    $form->fieldset('Contact', function (Form $f) {
        $f->text('customer');
        $f->text('note');
    });
    $form->section('Extra', fn (Form $f) => $f->text('status'));
    $form->fieldset('More', fn (Form $f) => $f->text('amount'))->collapsed();
    $nodes = fsNodes($form);
    expect($nodes[0])->toMatchArray(['type' => 'fieldset', 'key' => 'fieldset-1', 'title' => 'Contact'])
        ->and($nodes[0])->not->toHaveKey('collapsed')
        ->and(array_column(array_column($nodes[0]['children'], 'field'), 'name'))->toBe(['customer', 'note'])
        ->and($nodes[1])->toMatchArray(['type' => 'section', 'key' => 'section-1'])
        ->and($nodes[2])->toMatchArray(['type' => 'fieldset', 'key' => 'fieldset-2', 'collapsed' => true]);
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
});

it('returns a node that can be collapsed and expanded again', function () {
    $form = fsForm();
    $node = $form->fieldset('A', fn (Form $f) => $f->text('customer'));
    expect($node)->toBeInstanceOf(FieldsetNode::class);
    $node->collapsed();
    expect(fsNodes($form)[0]['collapsed'])->toBeTrue();
    $node->collapsed(false);
    expect(fsNodes($form)[0])->not->toHaveKey('collapsed');
});

it('keeps field paths flat and refuses a duplicate name', function () {
    $form = fsForm();
    $form->fieldset('A', fn (Form $f) => $f->text('customer'));
    expect(array_keys($form->fields()))->toBe(['customer'])
        ->and(fn () => $form->fieldset('B', fn (Form $f) => $f->text('customer')))->toThrow(InvalidArgumentException::class);
    // The failed declaration left nothing behind.
    expect(array_keys($form->fields()))->toBe(['customer']);
});

it('nests with sections, blocks, columns and other fieldsets, but not in a row', function () {
    $form = fsForm();
    $form->section('S', function (Form $s) {
        $s->fieldset('F', function (Form $f) {
            $f->fieldset('Inner', fn (Form $i) => $i->text('customer'));
            $f->block('B', fn (Form $b) => $b->text('note'));
        });
    });
    $form->columns(function (Form $c) {
        $c->column(6, fn (Form $col) => $col->fieldset('Col', fn (Form $f) => $f->text('status')));
        $c->column(6, fn (Form $col) => $col->text('amount'));
    });
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
    expect(fn () => fsForm()->row(fn (Form $r) => $r->fieldset('F', fn (Form $f) => $f->text('customer'))))->toThrow(InvalidArgumentException::class);
});

it('numbers fieldsets per form scope and keeps them after the creating hook reruns', function () {
    $form = fsForm();
    $form->repeater('tags', 'Tags', function (Form $row) {
        $row->fieldset('R', fn (Form $f) => $f->text('name'));
    });
    $form->fieldset('Root', fn (Form $f) => $f->text('customer'));
    $nodes = fsNodes($form);
    expect($nodes[1]['key'])->toBe('fieldset-1')
        ->and($nodes[0]['field']['nodes'][0]['key'])->toBe('fieldset-1')
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
    $hooked = fsForm();
    $hooked->fieldset('One', fn (Form $f) => $f->text('customer'));
    $hooked->creating(fn (Form $f) => $f->fieldset('Two', fn (Form $g) => $g->text('note')));
    $first = array_column(fsNodes($hooked), 'key');
    $second = array_column(fsNodes($hooked), 'key');
    expect($first)->toBe(['fieldset-1', 'fieldset-2'])->and($second)->toBe($first);
});

it('refuses a fieldset as a table column', function () {
    expect(fn () => fsForm()->table('t', 'T', fn (Form $row) => $row->fieldset('F', fn (Form $f) => $f->text('a'))))->toThrow(InvalidArgumentException::class);
});

it('copies a collapsed fieldset with the declaration', function () {
    $form = fsForm();
    $form->fieldset('A', fn (Form $f) => $f->text('customer'))->collapsed();
    $clone = clone $form;
    expect(fsNodes($clone)[0]['collapsed'])->toBeTrue();
});
