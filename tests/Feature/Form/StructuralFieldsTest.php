<?php

use Brume\Form\ClientRules;
use Brume\Form\Conditions;
use Brume\Form\DeclarationRegistry;
use Brume\Form\Fields\Field;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Form\FormValidator;
use Brume\Grid\Actions\Action;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class StRecord extends Model
{
    protected $table = 'structural_records';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['settings' => 'array', 'labels' => 'array', 'blocks' => 'array'];

    public function rows()
    {
        return $this->hasMany(StRow::class, 'record_id');
    }
}

/** The same table, but `plain` (a text column) holds the pairs, so the written bytes and order survive. */
class StTextRecord extends Model
{
    protected $table = 'structural_records';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['plain' => 'array'];
}

class StRow extends Model
{
    protected $table = 'structural_rows';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['meta' => 'array', 'notes' => 'array'];
}

/** A record whose JSON attributes have no cast at all. */
class StBareRecord extends Model
{
    protected $table = 'structural_records';

    protected $guarded = [];

    public $timestamps = false;
}

class StResource extends Resource
{
    protected string $model = StRecord::class;

    protected string $name = 'Structural';

    protected function grid(Grid $grid): void
    {
        $grid->column('title')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('title');
        $form->keyValue('settings', 'Settings')->keyLabel('Name')->valueLabel('Content')->max(5);
        $form->list('labels', 'Labels')->min(0)->max(4)->maxLength(10);
    }
}

function stForm(?Model $record = null, string $model = StRecord::class): Form
{
    return Form::make($model)->id('st')->forRecord($record)->submitTo('put', '/st')->urls(fn ($r) => ['edit' => '/st/'.$r->id]);
}

function stSave(Form $form, ?Model $record, array $values): array
{
    return (new FormSaver)->save($form, $record, Request::create('/', 'PUT', ['values' => $values]));
}

function stErrors(Form $form, array $values): array
{
    try {
        FormValidator::validate($form, $values);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

function stRaw(int $id, string $column = 'settings'): ?string
{
    return jsonNorm(DB::table('structural_records')->where('id', $id)->value($column));
}

function stPairs(array $map): array
{
    return array_map(fn ($key, $value) => ['key' => (string) $key, 'value' => $value], array_keys($map), array_values($map));
}

function stNodes(Form $form): array
{
    return $form->toSchema(Request::create('/'))['form']['nodes'];
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('structural', StResource::class));
    Route::getRoutes()->refreshNameLookups();
});

// ---- declarations and schema ----------------------------------------------------------------

it('serializes the four declarations exactly and the vendored schema accepts them', function () {
    $form = Form::make(StRecord::class)->id('st')->name('Record')->submitTo('post', '/st');
    $form->keyValue('settings', 'Settings')->keyLabel('Name')->valueLabel('Content')->max(10)->required();
    $form->list('labels', 'Labels')->min(1)->max(5)->maxLength(20)->sortable(false);
    $form->list('plain', 'Plain');
    $form->array('blocks', 'Blocks', fn (Form $row) => $row->text('name'));
    $form->table('grid', 'Grid', fn (Form $row) => $row->text('name'));
    $nodes = array_column(stNodes($form), 'field');
    expect($nodes[0])->toMatchArray(['type' => 'keyValue', 'name' => 'settings', 'keyLabel' => 'Name', 'valueLabel' => 'Content', 'max' => 10, 'required' => true])
        ->and($nodes[0]['rules'][0]['rule'])->toBe('required')
        ->and($nodes[0]['rules'])->toHaveCount(1)
        ->and($nodes[1])->toMatchArray(['type' => 'list', 'min' => 1, 'max' => 5, 'maxLength' => 20, 'sortable' => false])
        // `sortable` is always explicit: the client sorts only when it is exactly true.
        ->and($nodes[2]['sortable'])->toBeTrue()
        ->and($nodes[3])->toMatchArray(['type' => 'repeater', 'mode' => 'json'])->not->toHaveKey('layout')
        ->and($nodes[4])->toMatchArray(['type' => 'repeater', 'mode' => 'json', 'layout' => 'table']);
    $page = ['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))];
    expect(JsonSchema::errors($page, 'PageEnvelope'))->toBe([]);
    $edit = stForm(StRecord::create(['settings' => ['a' => 'b'], 'labels' => ['x']]));
    $edit->keyValue('settings', 'Settings');
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $edit->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
});

it('hands the client only the required rule for these fields', function () {
    $form = Form::make(StRecord::class);
    $form->keyValue('settings', 'S')->max(3)->required();
    $form->list('labels', 'L')->min(2)->max(3)->maxLength(4)->required();
    foreach ($form->fields() as $path => $field) {
        expect(array_column(ClientRules::for($field, $path), 'rule'))->toBe(['required']);
    }
});

it('refuses impossible declarations', function (Closure $declare) {
    expect($declare)->toThrow(InvalidArgumentException::class);
})->with([
    'keyValue max 0' => [fn () => Form::make(StRecord::class)->keyValue('a', 'A')->max(0)],
    'keyValue max 201' => [fn () => Form::make(StRecord::class)->keyValue('a', 'A')->max(201)],
    'list max 501' => [fn () => Form::make(StRecord::class)->list('a', 'A')->max(501)],
    'list negative min' => [fn () => Form::make(StRecord::class)->list('a', 'A')->min(-1)],
    'list maxLength 0' => [fn () => Form::make(StRecord::class)->list('a', 'A')->maxLength(0)],
    'list min above max' => [function () {
        $form = Form::make(StRecord::class)->submitTo('post', '/st');
        $form->list('a', 'A')->min(3)->max(2);
        $form->toSchema(Request::create('/'));
    }],
    'table with a section column' => [function () {
        $form = Form::make(StRecord::class);
        $form->table('t', 'T', fn (Form $row) => $row->section('S', fn (Form $s) => $s->text('a')));
    }],
    'table with a divider column' => [function () {
        $form = Form::make(StRecord::class);
        $form->table('t', 'T', function (Form $row) {
            $row->text('a');
            $row->divider();
        });
    }],
]);

it('refuses structural and rich columns in a table, and allows plain ones', function (string $type) {
    $declare = function (Form $row) use ($type) {
        match ($type) {
            'repeater' => $row->repeater('x', 'X', fn (Form $r) => $r->text('a')),
            'upload' => $row->image('x'),
            'richText' => $row->editor('x'),
            'keyValue' => $row->keyValue('x', 'X'),
            'list' => $row->list('x', 'X'),
            'custom' => $row->component('x', 'X', 'Widget'),
            'relationPicker' => null,
        };
    };
    if ($type === 'relationPicker') {
        return;
    }
    expect(fn () => Form::make(StRecord::class)->table('t', 'T', $declare))->toThrow(InvalidArgumentException::class);
    // Also when table() is applied to a repeater declared first.
    expect(fn () => Form::make(StRecord::class)->array('t', 'T', $declare)->table())->toThrow(InvalidArgumentException::class);
})->with(['repeater', 'upload', 'richText', 'keyValue', 'list', 'custom']);

it('allows plain columns and a table on a relation repeater', function () {
    $form = Form::make(StRecord::class)->submitTo('post', '/st');
    $form->table('t', 'T', function (Form $row) {
        $row->text('a');
        $row->number('b');
        $row->select('c')->options(['x' => 'X']);
        $row->multipleSelect('d')->options(['x' => 'X']);
        $row->tags('e');
        $row->switch('f');
        $row->hidden('g');
    });
    $form->table('rows', 'Rows', fn (Form $row) => $row->text('name'))->relation('rows');
    expect(array_column(array_column(stNodes($form), 'field'), 'layout'))->toBe(['table', 'table'])
        ->and(stNodes($form)[1]['field']['mode'])->toBe('relation');
});

it('keeps the new fields out of action forms, quick create and upload extras', function () {
    foreach ([fn (Form $form) => $form->keyValue('a', 'A'), fn (Form $form) => $form->list('a', 'A')] as $fields) {
        expect(fn () => Grid::make(CellItem::class)->quickCreate($fields)->quickForm())->toThrow(InvalidArgumentException::class)
            ->and(fn () => Action::make('bad', 'Bad')->form($fields))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Form::make(StRecord::class)->image('file')->extra($fields))->toThrow(InvalidArgumentException::class);
    }
});

// ---- keyValue: stored bytes, loading, normalising -------------------------------------------

it('stores an object whatever the keys look like, and an empty object when empty', function () {
    $record = StRecord::create();
    $pairs = [
        ['key' => '1', 'value' => 'a'], ['key' => '0', 'value' => ''], ['key' => '__proto__', 'value' => 'p'],
        ['key' => 'a.b', 'value' => 'dot'], ['key' => '  padded  ', 'value' => ' keep '], ['key' => '2', 'value' => '日本'],
    ];
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    stSave($form, $record, ['settings' => $pairs]);
    expect(stRaw($record->id))->toBe(jsonNorm('{"1":"a","0":"","__proto__":"p","a.b":"dot","padded":" keep ","2":"\\u65e5\\u672c"}'));
    $form = stForm($record->fresh());
    $form->keyValue('settings', 'S');
    // Reloading shows the same pairs (keys trimmed, values untouched). The column is native JSON,
    // so the order is the driver's; the text-column test below covers order.
    $shown = $form->toSchema(Request::create('/'))['values']['settings'];
    $byKey = fn (array $pairs) => collect($pairs)->sortBy('key', SORT_STRING)->values()->all();
    expect($byKey($shown))->toBe($byKey([
        ['key' => '1', 'value' => 'a'], ['key' => '0', 'value' => ''], ['key' => '__proto__', 'value' => 'p'],
        ['key' => 'a.b', 'value' => 'dot'], ['key' => 'padded', 'value' => ' keep '], ['key' => '2', 'value' => '日本'],
    ]));
    stSave($form, $record, ['settings' => []]);
    expect(stRaw($record->id))->toBe(jsonNorm('{}'));
    stSave($form, $record, ['settings' => [['key' => ' ', 'value' => ''], ['key' => '', 'value' => '']]]);
    expect(stRaw($record->id))->toBe(jsonNorm('{}'));
    stSave($form, $record, ['settings' => [['key' => '1', 'value' => 'only']]]);
    expect(stRaw($record->id))->toBe(jsonNorm('{"1":"only"}'));
    stSave($form, $record, ['settings' => null]);
    expect(stRaw($record->id))->toBe(jsonNorm('{}'));
});

it('rejects a duplicate key on its second row and never merges silently', function (array $rows, array $expected) {
    $record = StRecord::create(['settings' => ['keep' => 'me']]);
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    $errors = stErrors($form, ['settings' => $rows]);
    expect(array_keys($errors))->toBe($expected);
    if ($expected !== []) {
        expect(fn () => stSave($form, $record, ['settings' => $rows]))->toThrow(ValidationException::class)
            ->and(stRaw($record->id))->toBe(jsonNorm('{"keep":"me"}'));
    }
})->with([
    'plain duplicate' => [[['key' => 'a', 'value' => '1'], ['key' => 'b', 'value' => '2'], ['key' => 'a', 'value' => '3']], ['settings.2.key']],
    'differs only by surrounding spaces' => [[['key' => 'a', 'value' => '1'], ['key' => ' a ', 'value' => '2']], ['settings.1.key']],
    'case differs' => [[['key' => 'a', 'value' => '1'], ['key' => 'A', 'value' => '2']], []],
    'numeric look-alikes differ' => [[['key' => '1', 'value' => 'x'], ['key' => '01', 'value' => 'y'], ['key' => '1.0', 'value' => 'z']], []],
    'empty key with a value' => [[['key' => '', 'value' => 'v']], ['settings.0.key']],
    'whitespace key with a value' => [[['key' => "\u{3000}", 'value' => 'v']], ['settings.0.key']],
    'every later duplicate' => [[['key' => 'a', 'value' => ''], ['key' => 'a', 'value' => ''], ['key' => 'a', 'value' => '']], ['settings.1.key', 'settings.2.key']],
]);

it('reports a second identical too long key as too long, not as a duplicate, and measures lengths in code points', function () {
    $form = stForm();
    $form->keyValue('settings', 'S');
    $long = str_repeat('鍵', 256);
    $errors = stErrors($form, ['settings' => [['key' => $long, 'value' => 'a'], ['key' => $long, 'value' => 'b'], ['key' => str_repeat('鍵', 255), 'value' => str_repeat('值', 65535)], ['key' => 'v', 'value' => str_repeat('值', 65536)]]]);
    // One message per cell: the second long key is reported as too long, never as a duplicate.
    expect(array_keys($errors))->toBe(['settings.0.key', 'settings.1.key', 'settings.3.value'])
        ->and($errors['settings.1.key'][0])->toBe($errors['settings.0.key'][0]);
});

it('counts pairs against 200, or a lower max, and reports count then rows', function () {
    $form = stForm();
    $form->keyValue('settings', 'S')->max(2);
    $rows = [['key' => 'a', 'value' => ''], ['key' => 'b', 'value' => ''], ['key' => 'a', 'value' => '']];
    expect(array_keys(stErrors($form, ['settings' => $rows])))->toBe(['settings', 'settings.2.key']);
    $form = stForm();
    $form->keyValue('settings', 'S');
    $many = fn (int $n) => array_map(fn ($i) => ['key' => "k$i", 'value' => ''], range(1, $n));
    expect(stErrors($form, ['settings' => $many(200)]))->toBe([])
        ->and(array_keys(stErrors($form, ['settings' => $many(201)])))->toBe(['settings']);
});

it('makes required mean at least one pair, with that single error', function (mixed $value) {
    $form = stForm();
    $form->keyValue('settings', 'S')->required();
    expect(stErrors($form, ['settings' => $value]))->toHaveKey('settings')->and(count(stErrors($form, ['settings' => $value])))->toBe(1);
})->with([[null], [[]], [[['key' => ' ', 'value' => '']]], [[['key' => '', 'value' => '']]]]);

it('does not require anything unless asked, and accepts null and a blank row', function () {
    $form = stForm();
    $form->keyValue('settings', 'S');
    expect(stErrors($form, ['settings' => null]))->toBe([])
        ->and(stErrors($form, ['settings' => []]))->toBe([])
        ->and(stErrors($form, []))->toBe([]);
    $form = stForm();
    $form->keyValue('settings', 'S')->required();
    expect(stErrors($form, ['settings' => [['key' => 'a', 'value' => '']]]))->toBe([]);
});

it('treats a wrong shape as a generic 422, never a crash', function (mixed $value) {
    $form = stForm();
    $form->keyValue('settings', 'S');
    expect(stErrors($form, ['settings' => $value]))->toHaveKey('settings');
})->with([
    'string' => ['x'], 'empty string' => [''], 'number' => [3], 'true' => [true],
    'object map' => [(object) ['a' => 'b']], 'assoc map' => [['a' => 'b']],
    'row without value' => [[['key' => 'a']]], 'row not an object' => [['a']], 'non-string value' => [[['key' => 'a', 'value' => 1]]],
    'non-string key' => [[['key' => 1, 'value' => 'a']]], 'array value' => [[['key' => 'a', 'value' => ['x']]]],
]);

it('reads null as an empty string, as ConvertEmptyStringsToNull leaves it', function () {
    $record = StRecord::create();
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    $form->list('labels', 'L');
    stSave($form, $record, ['settings' => [['key' => 'a', 'value' => null], ['key' => null, 'value' => null], ['key' => 'b', 'value' => 'x']], 'labels' => [null, 'one', '']]);
    expect(stRaw($record->id))->toBe(jsonNorm('{"a":"","b":"x"}'))->and(stRaw($record->id, 'labels'))->toBe(jsonNorm('["one"]'));
    expect(array_keys(stErrors($form, ['settings' => [['key' => null, 'value' => 'v']]])))->toBe(['settings.0.key']);
});

it('loads every accepted legacy shape in the same order', function (?string $stored, array $expected) {
    $id = DB::table('structural_records')->insertGetId(['settings' => $stored]);
    $form = stForm(StRecord::find($id));
    $form->keyValue('settings', 'S');
    $pairs = $form->toSchema(Request::create('/'))['values']['settings'];
    // Pair order is the database's on a native JSON column (MySQL sorts keys), so compare an
    // object by key. Order itself is covered with a text column in the order test below.
    if (is_string($stored) && str_starts_with($stored, '{')) {
        $by = fn (array $a, array $b) => strcmp($a['key'], $b['key']);
        usort($pairs, $by);
        usort($expected, $by);
    }
    expect($pairs)->toBe($expected);
})->with([
    'object' => ['{"b":"2","a":"1"}', [['key' => 'b', 'value' => '2'], ['key' => 'a', 'value' => '1']]],
    'numeric keys' => ['{"1":"a","0":"b"}', [['key' => '1', 'value' => 'a'], ['key' => '0', 'value' => 'b']]],
    'list' => ['["x","y"]', [['key' => '0', 'value' => 'x'], ['key' => '1', 'value' => 'y']]],
    'empty list' => ['[]', []],
    'empty object' => ['{}', []],
    'null' => [null, []],
    'json null' => ['null', []],
    'scalars become text' => ['{"n":5,"t":true,"f":false,"z":null,"o":{"k":1}}', [['key' => 'n', 'value' => '5'], ['key' => 't', 'value' => 'true'], ['key' => 'f', 'value' => 'false'], ['key' => 'z', 'value' => ''], ['key' => 'o', 'value' => '{"k":1}']]],
]);

it('refuses to save a keyValue into an attribute without a json cast', function () {
    $record = StBareRecord::create();
    $form = Form::make(StBareRecord::class)->id('bare')->submitTo('put', '/bare')->urls(fn ($r) => ['edit' => '/bare/'.$r->id]);
    $form->keyValue('settings', 'S');
    expect(fn () => stSave($form, $record, ['settings' => [['key' => 'a', 'value' => 'b']]]))->toThrow(LogicException::class, 'cast');
    expect(stRaw($record->id))->toBeNull();
});

it('refuses a key PHP cannot store, with a cell error', function () {
    $form = stForm();
    $form->keyValue('settings', 'S');
    expect(array_keys(stErrors($form, ['settings' => [['key' => "\0a", 'value' => 'x']]])))->toBe(['settings.0.key']);
});

it('lets a writer see the normalised pairs', function () {
    $record = StRecord::create();
    $seen = null;
    $form = stForm($record);
    $form->keyValue('settings', 'S')->saveUsing(function ($model, $value) use (&$seen) {
        $seen = $value;
    });
    stSave($form, $record, ['settings' => [['key' => ' a ', 'value' => 'b'], ['key' => '', 'value' => '']]]);
    expect($seen)->toBe([['key' => 'a', 'value' => 'b']]);
});

// ---- list -----------------------------------------------------------------------------------

it('drops whitespace-only items, keeps the rest untouched and in order, stores a list', function () {
    $record = StRecord::create();
    $form = stForm($record);
    $form->list('labels', 'L');
    stSave($form, $record, ['labels' => ['', '  ', ' a ', "\u{FEFF}", 'b', ' a ', "\u{3000}"]]);
    expect(stRaw($record->id, 'labels'))->toBe(jsonNorm('[" a ","b"," a "]'));
    stSave($form, $record, ['labels' => ['', ' ']]);
    expect(stRaw($record->id, 'labels'))->toBe(jsonNorm('[]'));
    stSave($form, $record, ['labels' => null]);
    expect(stRaw($record->id, 'labels'))->toBe(jsonNorm('[]'));
});

it('checks list counts after dropping, and item length in code points', function () {
    $form = stForm();
    $form->list('labels', 'L')->min(2)->max(3)->maxLength(3);
    expect(array_keys(stErrors($form, ['labels' => ['a', ' ', '']])))->toBe(['labels'])
        ->and(stErrors($form, ['labels' => ['a', ' ', 'b']]))->toBe([])
        // min applies to an empty, non-required list as well, null is not a value to count.
        ->and(array_keys(stErrors($form, ['labels' => []])))->toBe(['labels'])
        ->and(stErrors($form, ['labels' => null]))->toBe([])
        ->and(array_keys(stErrors($form, ['labels' => ['a', 'b', 'c', 'd']])))->toBe(['labels'])
        ->and(stErrors($form, ['labels' => ['日本語', 'abc']]))->toBe([])
        ->and(array_keys(stErrors($form, ['labels' => ['日本語1', 'ok', '', 'toolong']])))->toBe(['labels.0', 'labels.2']);
});

it('reports item errors at the index after dropping blanks, even next to a count error', function () {
    $form = stForm();
    $form->list('labels', 'L')->max(1)->maxLength(2);
    expect(array_keys(stErrors($form, ['labels' => ['', 'abc', ' ', 'de', 'fgh']])))->toBe(['labels', 'labels.0', 'labels.2']);
});

it('refuses 501 items, an item of 300 characters and non-strings', function () {
    $form = stForm();
    $form->list('labels', 'L');
    $items = fn (int $n) => array_map(fn ($i) => "i$i", range(1, $n));
    expect(stErrors($form, ['labels' => $items(500)]))->toBe([])
        ->and(array_keys(stErrors($form, ['labels' => $items(501)])))->toBe(['labels'])
        ->and(array_keys(stErrors($form, ['labels' => [str_repeat('x', 300)]])))->toBe(['labels.0'])
        ->and(stErrors($form, ['labels' => [str_repeat('x', 255)]]))->toBe([]);
    foreach ([['a', 1], ['a', true], ['a', ['b']], 'x', '', 3, ['k' => 'v'], (object) []] as $wrong) {
        expect(stErrors($form, ['labels' => $wrong]))->toHaveKey('labels');
    }
    // A cap above 500 cannot be declared, and the item default does not move with max.
    $form = stForm();
    $form->list('labels', 'L')->max(500);
    expect(array_keys(stErrors($form, ['labels' => $items(501)])))->toBe(['labels']);
});

it('makes a required list mean at least one kept item, with that single error', function (mixed $value) {
    $form = stForm();
    $form->list('labels', 'L')->required()->min(3);
    expect(array_keys(stErrors($form, ['labels' => $value])))->toBe(['labels']);
})->with([[null], [[]], [['', ' ']]]);

it('loads lists, scalars and null as strings', function (?string $stored, array $expected) {
    $id = DB::table('structural_records')->insertGetId(['labels' => $stored]);
    $form = stForm(StRecord::find($id));
    $form->list('labels', 'L');
    expect($form->toSchema(Request::create('/'))['values']['labels'])->toBe($expected);
})->with([
    'list' => ['["b","a","b"]', ['b', 'a', 'b']], 'null' => [null, []], 'scalars' => ['[1,true,"x"]', ['1', 'true', 'x']],
    'object' => ['{"x":"1","y":"2"}', ['1', '2']], 'empty' => ['[]', []],
]);

it('says the list is sortable by default and lets it be switched off', function () {
    $form = Form::make(StRecord::class)->submitTo('post', '/st');
    $form->list('a', 'A');
    $form->list('b', 'B')->sortable(false);
    $form->list('c', 'C')->sortable(false)->sortable();
    expect(array_column(array_column(stNodes($form), 'field'), 'sortable'))->toBe([true, false, true]);
});

// ---- over HTTP ------------------------------------------------------------------------------

it('stores and updates through the resource routes, and answers 422 with cell paths', function () {
    $stored = $this->postJson('/admin/structural', ['values' => ['title' => 'T', 'settings' => [['key' => '1', 'value' => 'a'], ['key' => ' x ', 'value' => 'b']], 'labels' => ['', 'one', ' ']]])->assertOk();
    $id = $stored->json('id');
    expect(stRaw($id))->toBe(jsonNorm('{"1":"a","x":"b"}'))->and(stRaw($id, 'labels'))->toBe(jsonNorm('["one"]'));
    $this->putJson("/admin/structural/$id", ['values' => ['settings' => [['key' => 'a', 'value' => ''], ['key' => 'a ', 'value' => '']]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['settings.1.key'])->assertJsonMissingValidationErrors(['settings.0.key']);
    expect(stRaw($id))->toBe(jsonNorm('{"1":"a","x":"b"}'));
    $this->putJson("/admin/structural/$id", ['values' => ['settings' => [['key' => 'a', 'value' => '']], 'labels' => array_fill(0, 5, 'x')]])
        ->assertUnprocessable()->assertJsonValidationErrors(['labels']);
    $this->putJson("/admin/structural/$id", ['values' => ['labels' => [str_repeat('y', 11)]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['labels.0']);
    $this->putJson("/admin/structural/$id", ['values' => ['settings' => 'nope', 'labels' => 'nope']])
        ->assertUnprocessable()->assertJsonValidationErrors(['settings', 'labels']);
    $this->putJson("/admin/structural/$id", ['values' => ['settings' => (object) ['a' => 'b'], 'labels' => ['a', 1]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['settings', 'labels']);
    $this->putJson("/admin/structural/$id", ['values' => ['settings' => stPairs(array_fill_keys(range(1, 6), 'v'))]])
        ->assertUnprocessable()->assertJsonValidationErrors(['settings']);
    expect(stRaw($id))->toBe(jsonNorm('{"1":"a","x":"b"}'));
    $this->putJson("/admin/structural/$id", ['values' => ['settings' => [], 'labels' => []]])->assertOk();
    expect(stRaw($id))->toBe(jsonNorm('{}'))->and(stRaw($id, 'labels'))->toBe(jsonNorm('[]'));
    $edit = $this->get("/admin/structural/$id/edit", ['X-Brume-Form' => '1'])->assertOk();
    expect($edit->json('page.values.settings'))->toBe([])->and($edit->json('page.values.labels'))->toBe([])
        ->and(JsonSchema::errors($edit->json(), 'PageEnvelope'))->toBe([]);
});

it('keeps a numeric-keyed object an object through a form-encoded save', function () {
    $record = StRecord::create();
    $this->post('/admin/structural', ['values' => ['settings' => [['key' => '0', 'value' => 'a'], ['key' => '1', 'value' => 'b']]]], ['Accept' => 'application/json'])->assertOk();
    $id = StRecord::query()->latest('id')->value('id');
    expect(stRaw($id))->toBe(jsonNorm('{"0":"a","1":"b"}'));
    unset($record);
});

// ---- inside rows ----------------------------------------------------------------------------

it('saves both fields inside json repeater rows, row by row, with row error paths', function () {
    $record = StRecord::create();
    $declare = function (Form $f) {
        $f->repeater('blocks', 'Blocks', function (Form $row) {
            $row->text('name');
            $row->keyValue('meta', 'Meta')->required();
            $row->list('notes', 'Notes')->max(2);
        });
    };
    $form = stForm($record);
    $declare($form);
    stSave($form, $record, ['blocks' => [
        ['_brume' => ['key' => 'a'], 'name' => 'one', 'meta' => [['key' => '1', 'value' => 'x'], ['key' => '', 'value' => '']], 'notes' => ['', 'n']],
        ['_brume' => ['key' => 'b'], 'name' => 'two', 'meta' => [['key' => ' k ', 'value' => '']], 'notes' => []],
    ]]);
    expect(stRaw($record->id, 'blocks'))->toBe(jsonNorm('[{"_brume":{"key":"a"},"name":"one","meta":{"1":"x"},"notes":["n"]},{"_brume":{"key":"b"},"name":"two","meta":{"k":""},"notes":[]}]'));
    $form = stForm($record->fresh());
    $declare($form);
    $shown = $form->toSchema(Request::create('/'))['values']['blocks'];
    expect($shown[0]['meta'])->toBe([['key' => '1', 'value' => 'x']])->and($shown[1]['meta'])->toBe([['key' => 'k', 'value' => '']]);
    $errors = stErrors($form, ['blocks' => [
        ['_brume' => ['key' => 'a'], 'name' => 'one', 'meta' => [['key' => 'a', 'value' => ''], ['key' => 'a', 'value' => '']], 'notes' => ['a', 'b', 'c']],
        ['_brume' => ['key' => 'b'], 'name' => 'two', 'meta' => [], 'notes' => []],
    ]]);
    // A row that fails stops the check there, as with every other field in a repeater.
    expect(array_keys($errors))->toBe(['blocks.0.meta.1.key', 'blocks.0.notes']);
    expect(array_keys(stErrors($form, ['blocks' => [['_brume' => ['key' => 'b'], 'name' => 'two', 'meta' => [], 'notes' => []]]])))->toBe(['blocks.0.meta']);
    // An empty keyValue next to a populated one keeps `{}`, not `[]`, in a row.
    stSave($form, $record, ['blocks' => [['_brume' => ['key' => 'a'], 'name' => 'x', 'meta' => [['key' => 'z', 'value' => '']], 'notes' => []]]]);
    $form = stForm($record->fresh());
    $form->repeater('blocks', 'Blocks', function (Form $row) {
        $row->text('name');
        $row->keyValue('meta', 'Meta');
        $row->list('notes', 'Notes');
    });
    stSave($form, $record, ['blocks' => [['_brume' => ['key' => 'a'], 'name' => 'x', 'meta' => [], 'notes' => []]]]);
    expect(stRaw($record->id, 'blocks'))->toBe(jsonNorm('[{"_brume":{"key":"a"},"name":"x","meta":{},"notes":[]}]'));
});

it('saves both fields inside relation rows and reports the row path', function () {
    $record = StRecord::create();
    $row = $record->rows()->create(['name' => 'old', 'meta' => ['k' => 'v'], 'notes' => ['n']]);
    $declare = function (Form $f) {
        $f->repeater('rows', 'Rows', function (Form $r) {
            $r->text('name');
            $r->keyValue('meta', 'Meta');
            $r->list('notes', 'Notes')->maxLength(3);
        })->relation('rows');
    };
    $form = stForm($record);
    $declare($form);
    $shown = $form->toSchema(Request::create('/'))['values']['rows'];
    expect($shown[0]['meta'])->toBe([['key' => 'k', 'value' => 'v']])->and($shown[0]['notes'])->toBe(['n']);
    stSave($form, $record, ['rows' => [
        ['_brume' => ['key' => 'record:'.$row->id, 'id' => (string) $row->id], 'name' => 'old', 'meta' => [['key' => '7', 'value' => 'x'], ['key' => ' ', 'value' => '']], 'notes' => ['', 'ab']],
        ['_brume' => ['key' => 'new'], 'name' => 'new', 'meta' => [], 'notes' => ['x']],
    ]]);
    $raw = DB::table('structural_rows')->orderBy('id')->get(['meta', 'notes'])->map(fn ($r) => [jsonNorm($r->meta), jsonNorm($r->notes)])->all();
    expect($raw)->toBe([['{"7":"x"}', '["ab"]'], ['{}', '["x"]']]);
    $form = stForm($record->fresh());
    $declare($form);
    $bad = [['_brume' => ['key' => 'record:'.$row->id, 'id' => (string) $row->id], 'name' => 'old', 'meta' => [['key' => 'a', 'value' => ''], ['key' => 'a', 'value' => '']], 'notes' => ['toolong']]];
    expect(fn () => stSave($form, $record, ['rows' => $bad]))->toThrow(ValidationException::class);
    try {
        stSave($form, $record, ['rows' => $bad]);
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain('rows.0.meta.1.key', 'rows.0.notes.0');
    }
});

// ---- hidden branches stay untouched ---------------------------------------------------------

it('ignores a required keyValue or list a condition hides, and leaves its stored value alone', function () {
    $record = StRecord::create(['title' => 'off', 'settings' => ['keep' => 'me'], 'labels' => ['kept']]);
    $form = stForm($record);
    $form->text('title');
    $form->keyValue('settings', 'S')->required()->showWhen(Conditions::eq(Conditions::root('title'), 'on'));
    $form->list('labels', 'L')->required()->min(2)->showWhen(Conditions::eq(Conditions::root('title'), 'on'));
    // The client sends the hidden drafts; the server ignores them whatever they hold.
    stSave($form, $record, ['title' => 'off', 'settings' => 'forged', 'labels' => 'forged']);
    expect(stRaw($record->id))->toBe(jsonNorm('{"keep":"me"}'))->and(stRaw($record->id, 'labels'))->toBe(jsonNorm('["kept"]'));
    stSave($form, $record, ['title' => 'off', 'settings' => [['key' => 'x', 'value' => 'y']], 'labels' => ['a', 'b']]);
    expect(stRaw($record->id))->toBe(jsonNorm('{"keep":"me"}'))->and(stRaw($record->id, 'labels'))->toBe(jsonNorm('["kept"]'));
    expect(array_keys(stErrors($form, ['title' => 'on', 'settings' => [], 'labels' => ['a']])))->toBe(['settings', 'labels']);
});

it('ignores hidden branches per row when two rows chose differently', function () {
    $record = StRecord::create();
    $form = stForm($record);
    $form->repeater('blocks', 'Blocks', function (Form $row) {
        $row->text('name');
        $row->keyValue('meta', 'Meta')->required()->showWhen(Conditions::eq(Conditions::row('name'), 'show'));
        $row->list('notes', 'Notes')->required()->showWhen(Conditions::eq(Conditions::row('name'), 'show'));
    });
    stSave($form, $record, ['blocks' => [
        ['_brume' => ['key' => 'a'], 'name' => 'hide', 'meta' => [], 'notes' => []],
        ['_brume' => ['key' => 'b'], 'name' => 'show', 'meta' => [['key' => 'k', 'value' => 'v']], 'notes' => ['n']],
    ]]);
    expect(json_decode(stRaw($record->id, 'blocks'), true))->toHaveCount(2);
    expect(array_keys(stErrors($form, ['blocks' => [
        ['_brume' => ['key' => 'a'], 'name' => 'hide', 'meta' => [], 'notes' => []],
        ['_brume' => ['key' => 'b'], 'name' => 'show', 'meta' => [], 'notes' => []],
    ]])))->toBe(['blocks.1.meta', 'blocks.1.notes']);
});

// ---- conditions -----------------------------------------------------------------------------

it('evaluates empty on a keyValue and a list as submitted', function () {
    $form = stForm();
    $form->keyValue('settings', 'S');
    $form->list('labels', 'L');
    $form->text('title')->showWhen(Conditions::not(Conditions::empty(Conditions::root('settings'))));
    $form->text('plain')->showWhen(Conditions::empty(Conditions::root('labels')));
    $title = fn (array $values) => array_key_exists('title', FormValidator::validate($form, $values + ['title' => 'T', 'plain' => 'P']));
    expect($title(['settings' => [['key' => ' ', 'value' => '']]]))->toBeFalse()
        ->and($title(['settings' => [['key' => 'a', 'value' => '']]]))->toBeTrue()
        ->and(array_key_exists('plain', FormValidator::validate($form, ['labels' => ['', ' '], 'plain' => 'P'])))->toBeTrue()
        ->and(array_key_exists('plain', FormValidator::validate($form, ['labels' => ['a'], 'plain' => 'P'])))->toBeFalse();
});

it('refuses any other operator on a keyValue or list target', function (Closure $condition) {
    $form = Form::make(StRecord::class)->submitTo('post', '/st');
    $form->keyValue('settings', 'S');
    $form->list('labels', 'L');
    $form->text('title')->showWhen($condition(Conditions::root('settings')));
    expect(fn () => new DeclarationRegistry($form->fields(), new StRecord))->toThrow(InvalidArgumentException::class, 'empty');
    $form = Form::make(StRecord::class)->submitTo('post', '/st');
    $form->list('labels', 'L');
    $form->text('title')->enableWhen($condition(Conditions::root('labels')));
    expect(fn () => $form->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class);
})->with([
    'eq' => [fn ($path) => Conditions::eq($path, 'a')],
    'ne' => [fn ($path) => Conditions::ne($path, 'a')],
    'in' => [fn ($path) => Conditions::in($path, ['a'])],
    'inside not' => [fn ($path) => Conditions::not(Conditions::eq($path, 'a'))],
    'inside all' => [fn ($path) => Conditions::all(Conditions::empty($path), Conditions::ne($path, 'a'))],
    'inside any' => [fn ($path) => Conditions::any(Conditions::in($path, ['a']), Conditions::empty($path))],
]);

it('allows empty, also negated and combined, on those targets', function () {
    $form = Form::make(StRecord::class)->submitTo('post', '/st');
    $form->keyValue('settings', 'S');
    $form->list('labels', 'L');
    $form->text('a')->showWhen(Conditions::all(Conditions::empty(Conditions::root('settings')), Conditions::not(Conditions::empty(Conditions::root('labels')))));
    expect(new DeclarationRegistry($form->fields(), new StRecord))->toBeInstanceOf(DeclarationRegistry::class);
});

// ---- messages -------------------------------------------------------------------------------

it('localises the messages in every language', function (string $locale, string $keyRequired, string $max) {
    app()->setLocale($locale);
    $form = stForm();
    $form->keyValue('settings', 'S')->max(1);
    $errors = stErrors($form, ['settings' => [['key' => '', 'value' => 'a'], ['key' => 'b', 'value' => '']]]);
    expect($errors['settings'][0])->toBe($max)->and($errors['settings.0.key'][0])->toBe($keyRequired);
    $form = stForm();
    $form->list('labels', 'L')->min(2);
    expect(stErrors($form, ['labels' => ['a']])['labels'][0])->not->toContain('brume::');
})->with([['en', 'Enter a key', 'Too many pairs (limit 1).'], ['zh_TW', '請輸入鍵', '最多 1 組'], ['zh_CN', '请输入键', '最多 1 组']]);

it('keeps Field::jsTrim as the only trim', function () {
    expect(Field::jsTrim("\u{FEFF}\u{A0} a \u{3000}"))->toBe('a');
});

it('keeps U+0085 and U+200B as characters, since JavaScript trim() does not strip them', function () {
    $record = StRecord::create();
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    $form->list('labels', 'L');
    stSave($form, $record, ['settings' => [['key' => "\u{85}", 'value' => ''], ['key' => "\u{200B}", 'value' => '']], 'labels' => ["\u{85}", "\u{200B}"]]);
    expect(json_decode(stRaw($record->id), true))->toBe(["\u{85}" => '', "\u{200B}" => ''])
        ->and(json_decode(stRaw($record->id, 'labels'), true))->toBe(["\u{85}", "\u{200B}"]);
});

it('counts astral code points once, at exactly 255 and 256', function () {
    $form = stForm();
    $form->keyValue('settings', 'S');
    $form->list('labels', 'L');
    $ok = str_repeat('😀', 255);
    $long = str_repeat('😀', 256);
    expect(stErrors($form, ['settings' => [['key' => $ok, 'value' => '']], 'labels' => [$ok]]))->toBe([])
        ->and(array_keys(stErrors($form, ['settings' => [['key' => $long, 'value' => '']]])))->toBe(['settings.0.key'])
        ->and(array_keys(stErrors($form, ['labels' => [$long]])))->toBe(['labels.0']);
});

it('stores an object over a legacy list, whatever Eloquent thinks is dirty', function () {
    $id = DB::table('structural_records')->insertGetId(['settings' => '[]']);
    $record = StRecord::find($id);
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    stSave($form, $record, ['settings' => []]);
    expect(stRaw($id))->toBe(jsonNorm('{}'));
    DB::table('structural_records')->where('id', $id)->update(['settings' => '["a"]']);
    $record = StRecord::find($id);
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    stSave($form, $record, ['settings' => [['key' => '0', 'value' => 'a']]]);
    expect(stRaw($id))->toBe(jsonNorm('{"0":"a"}'));
});

it('answers 422, not 500, for invalid UTF-8', function (string $field, mixed $value) {
    $id = StRecord::create()->id;
    $this->put("/admin/structural/$id", ['values' => [$field => $value]], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'key' => ['settings', [['key' => "a\xFF", 'value' => 'v']]],
    'value' => ['settings', [['key' => 'a', 'value' => "v\xC3"]]],
    'item' => ['labels', ['ok', "b\x80"]],
]);

it('keeps pair order in a text column with an array cast', function () {
    $id = DB::table('structural_records')->insertGetId(['plain' => '{"b":"2","a":"1"}']);
    $form = stForm(StTextRecord::find($id), StTextRecord::class);
    $form->keyValue('plain', 'P');
    expect($form->toSchema(Request::create('/'))['values']['plain'])->toBe([['key' => 'b', 'value' => '2'], ['key' => 'a', 'value' => '1']]);
    $record = StTextRecord::find($id);
    stSave($form, $record, ['plain' => [['key' => 'z', 'value' => '1'], ['key' => 'a', 'value' => '2']]]);
    expect(DB::table('structural_records')->where('id', $id)->value('plain'))->toBe('{"z":"1","a":"2"}');
});

it('does not touch a record whose stored value only differs in bytes', function (string $stored, array $pairs) {
    $id = DB::table('structural_records')->insertGetId(['settings' => $stored]);
    $record = StRecord::find($id);
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    $updates = 0;
    DB::listen(function ($query) use (&$updates) {
        $updates += str_starts_with(strtolower($query->sql), 'update') ? 1 : 0;
    });
    stSave($form, $record, ['settings' => $pairs]);
    expect($updates)->toBe(0)->and($record->isDirty('settings'))->toBeFalse()->and($record->wasChanged('settings'))->toBeFalse();
})->with([
    'spaces after the colon' => ['{"a": "b"}', [['key' => 'a', 'value' => 'b']]],
    'unescaped CJK' => ['{"鍵":"值"}', [['key' => '鍵', 'value' => '值']]],
    'escaped CJK' => ['{"\\u9375":"\\u503c"}', [['key' => '鍵', 'value' => '值']]],
    'empty object with a space' => ['{ }', []],
]);

it('still converts a stored list to an object when the decoded value is equal', function (string $stored, array $pairs, string $expected) {
    $id = DB::table('structural_records')->insertGetId(['settings' => $stored]);
    $record = StRecord::find($id);
    $form = stForm($record);
    $form->keyValue('settings', 'S');
    stSave($form, $record, ['settings' => $pairs]);
    expect(stRaw($id))->toBe(jsonNorm($expected));
})->with([
    'empty list' => ['[]', [], '{}'],
    'spaced empty list' => ['[ ]', [], '{}'],
    'list' => ['["a"]', [['key' => '0', 'value' => 'a']], '{"0":"a"}'],
]);

it('rejects a text length on a keyValue', function () {
    $field = stForm()->keyValue('settings', 'S');
    expect(fn () => $field->minLength(1))->toThrow(LogicException::class)
        ->and(fn () => $field->maxLength(5))->toThrow(LogicException::class)
        ->and($field->settings())->not->toHaveKey('maxLength')->not->toHaveKey('minLength');
});
