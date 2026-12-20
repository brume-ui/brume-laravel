<?php

use Brume\Form\ClientRules;
use Brume\Form\ConditionPath;
use Brume\Form\Conditions;
use Brume\Form\DeclarationRegistry;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Form\FormValidator;
use Brume\Form\TreeModel;
use Brume\Grid\Actions\Action;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Options\OptionContext;
use Brume\Options\OptionSource;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class ChRecord extends Model
{
    protected $table = 'structural_choice_records';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['perms' => 'array', 'picks' => 'array', 'blocks' => 'array'];

    public function rows()
    {
        return $this->hasMany(ChRow::class, 'record_id');
    }
}

class ChRow extends Model
{
    protected $table = 'structural_rows';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['meta' => 'array', 'notes' => 'array'];
}

/** The legacy column holds Dcat's comma-joined ids and has no cast. */
class ChLegacyRecord extends Model
{
    protected $table = 'structural_choice_records';

    protected $guarded = [];

    public $timestamps = false;
}

class ChNode extends Model
{
    protected $guarded = [];

    public $timestamps = false;
}

/** 1 A (2 A1, 3 A2), 4 B (5 B1): ids are integers, as a database hands them over. */
function chRows(): array
{
    return [
        ['id' => 1, 'name' => 'A', 'parent_id' => 0],
        ['id' => 2, 'name' => 'A1', 'parent_id' => 1],
        ['id' => 3, 'name' => 'A2', 'parent_id' => 1],
        ['id' => 4, 'name' => 'B', 'parent_id' => 0],
        ['id' => 5, 'name' => 'B1', 'parent_id' => 4],
    ];
}

class ChResource extends Resource
{
    protected string $model = ChRecord::class;

    protected string $name = 'Choice';

    protected function grid(Grid $grid): void
    {
        $grid->column('title')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('title');
        $form->tree('perms', 'Permissions')->nodes(chRows());
        $form->listbox('picks', 'Picks')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma'])->max(2);
        $form->autocomplete('nick', 'Nick')->options(['ann', 'bob'])->maxLength(10);
    }
}

function chForm(?ChRecord $record = null): Form
{
    return Form::make(ChRecord::class)->id('ch')->forRecord($record)->submitTo('put', '/ch')->urls(fn ($r) => ['edit' => '/ch/'.$r->id]);
}

function chSave(Form $form, ?Model $record, array $values): array
{
    return (new FormSaver)->save($form, $record, Request::create('/', 'PUT', ['values' => $values]));
}

function chErrors(Form $form, array $values): array
{
    try {
        FormValidator::validate($form, $values);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

function chRaw(int $id, string $column = 'perms'): ?string
{
    return jsonNorm(DB::table('structural_choice_records')->where('id', $id)->value($column));
}

function chNodes(Form $form): array
{
    return array_column($form->toSchema(Request::create('/'))['form']['nodes'], 'field');
}

function chTreeForm(string $mode = 'leaves', ?ChRecord $record = null): Form
{
    $form = chForm($record);
    $tree = $form->tree('perms', 'Permissions')->nodes(chRows());
    match ($mode) {
        'all' => $tree->withParents(),
        'independent' => $tree->independent(),
        default => null,
    };

    return $form;
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('choices', ChResource::class));
    Route::getRoutes()->refreshNameLookups();
});

// ---- tree: canonicalisation shared with the client ------------------------------------------

dataset('treeCanonicalCases', function () {
    $cases = json_decode(file_get_contents(__DIR__.'/../../fixtures/tree/canonical.json'), true)['cases'];

    return array_combine(array_column($cases, 'name'), array_map(fn ($case) => [$case], $cases));
});

it('canonicalises exactly like the shared fixture', function (array $case) {
    expect(TreeModel::canonical($case['options'], $case['value'], $case['mode']))->toBe($case['expected']);
})->with('treeCanonicalCases');

it('runs all 38 shared canonical cases', function () {
    expect(json_decode(file_get_contents(__DIR__.'/../../fixtures/tree/canonical.json'), true)['cases'])->toHaveCount(38);
});

// ---- tree: declarations and schema ----------------------------------------------------------

it('serializes a tree as flat depth-first options with only value, label, depth and disabled', function () {
    $form = chForm();
    $form->tree('perms', 'Permissions')->nodes(chRows())->help('Pick');
    $form->tree('all', 'All')->nodes(chRows())->withParents()->expand(false);
    $form->tree('solo', 'Solo')->nodes(chRows())->independent();
    $nodes = chNodes($form);
    expect($nodes[0])->toMatchArray(['type' => 'tree', 'name' => 'perms', 'mode' => 'leaves', 'expanded' => true, 'help' => 'Pick'])
        ->and($nodes[0]['options'])->toBe([
            ['value' => '1', 'label' => 'A', 'depth' => 0],
            ['value' => '2', 'label' => 'A1', 'depth' => 1],
            ['value' => '3', 'label' => 'A2', 'depth' => 1],
            ['value' => '4', 'label' => 'B', 'depth' => 0],
            ['value' => '5', 'label' => 'B1', 'depth' => 1],
        ])
        ->and($nodes[1])->toMatchArray(['mode' => 'all', 'expanded' => false])
        ->and($nodes[2]['mode'])->toBe('independent');
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
});

it('reads rows from arrays, models and collections with configurable columns', function () {
    $rows = new Collection([
        new ChNode(['code' => 'x', 'label' => 'X', 'up' => null]),
        new ChNode(['code' => 'y', 'label' => 'Y', 'up' => 'x', 'off' => true]),
        ['code' => 'z', 'label' => 'Z', 'up' => 'y'],
    ]);
    $form = chForm();
    $form->tree('t', 'T')->nodes($rows)->idColumn('code')->titleColumn('label')->parentColumn('up')->rootParentId(null)->disabledColumn('off');
    expect(chNodes($form)[0]['options'])->toBe([
        ['value' => 'x', 'label' => 'X', 'depth' => 0],
        ['value' => 'y', 'label' => 'Y', 'depth' => 1, 'disabled' => true],
        ['value' => 'z', 'label' => 'Z', 'depth' => 2],
    ]);
});

it('treats empty and root parent ids as roots and keeps input order inside each parent', function () {
    $form = chForm();
    $form->tree('t', 'T')->nodes([
        ['id' => 'c', 'name' => 'C', 'parent_id' => 'a'],
        ['id' => 'a', 'name' => 'A', 'parent_id' => null],
        ['id' => 'b', 'name' => 'B', 'parent_id' => ''],
        ['id' => 'd', 'name' => 'D', 'parent_id' => 'a'],
        ['id' => 'e', 'name' => 'E', 'parent_id' => 0],
    ]);
    expect(array_column(chNodes($form)[0]['options'], 'value'))->toBe(['a', 'c', 'd', 'b', 'e']);
});

it('turns orphans into roots, with their own children below them', function () {
    $form = chForm();
    $form->tree('t', 'T')->nodes([
        ['id' => 1, 'name' => 'A', 'parent_id' => 0],
        ['id' => 2, 'name' => 'Lost', 'parent_id' => 99],
        ['id' => 3, 'name' => 'Child of lost', 'parent_id' => 2],
    ]);
    expect(array_map(fn ($o) => [$o['value'], $o['depth']], chNodes($form)[0]['options']))->toBe([['1', 0], ['2', 0], ['3', 1]]);
});

it('throws when the schema is built for a cycle and names the ids in it', function (array $rows, array $named) {
    try {
        chForm()->tree('t', 'T')->nodes($rows)->settings();
        $this->fail('expected a cycle error');
    } catch (InvalidArgumentException $e) {
        foreach ($named as $id) {
            expect($e->getMessage())->toContain((string) $id);
        }
    }
})->with([
    'two nodes' => [[['id' => 1, 'name' => 'a', 'parent_id' => 2], ['id' => 2, 'name' => 'b', 'parent_id' => 1], ['id' => 3, 'name' => 'c', 'parent_id' => 0]], [1, 2]],
    'self parent' => [[['id' => 7, 'name' => 'a', 'parent_id' => 7]], [7]],
    'three nodes under a root' => [[['id' => 1, 'name' => 'r', 'parent_id' => 0], ['id' => 'x', 'name' => 'a', 'parent_id' => 'z'], ['id' => 'y', 'name' => 'b', 'parent_id' => 'x'], ['id' => 'z', 'name' => 'c', 'parent_id' => 'y']], ['x', 'y', 'z']],
]);

it('refuses more than 2000 nodes, a depth beyond 20 and duplicate ids', function (Closure $rows) {
    expect(fn () => chForm()->tree('t', 'T')->nodes($rows())->settings())->toThrow(InvalidArgumentException::class);
})->with([
    '2001 nodes' => [fn () => array_map(fn ($i) => ['id' => $i, 'name' => 'n'.$i, 'parent_id' => 0], range(1, 2001))],
    'depth 21' => [fn () => array_map(fn ($i) => ['id' => $i, 'name' => 'n'.$i, 'parent_id' => $i - 1], range(1, 22))],
    'duplicate id' => [fn () => [['id' => 1, 'name' => 'a', 'parent_id' => 0], ['id' => '1', 'name' => 'b', 'parent_id' => 0]]],
]);

it('accepts 2000 nodes and depth 20 exactly', function () {
    $form = chForm();
    $form->tree('t', 'T')->nodes(array_map(fn ($i) => ['id' => $i, 'name' => 'n', 'parent_id' => 0], range(1, 2000)));
    $form->tree('u', 'U')->nodes(array_map(fn ($i) => ['id' => $i, 'name' => 'n', 'parent_id' => $i - 1], range(1, 21)));
    $nodes = chNodes($form);
    expect($nodes[0]['options'])->toHaveCount(2000)->and(end($nodes[1]['options'])['depth'])->toBe(20);
});

it('rejects option lists that break the invariants', function (array $options) {
    expect(fn () => TreeModel::assertOptions($options))->toThrow(InvalidArgumentException::class);
})->with([
    'first depth not 0' => [[['value' => 'a', 'label' => 'A', 'depth' => 1]]],
    'step of 2' => [[['value' => 'a', 'label' => 'A', 'depth' => 0], ['value' => 'b', 'label' => 'B', 'depth' => 2]]],
    'depth 21' => [array_map(fn ($i) => ['value' => 'n'.$i, 'label' => 'N', 'depth' => $i], range(0, 21))],
    'negative depth' => [[['value' => 'a', 'label' => 'A', 'depth' => 0], ['value' => 'b', 'label' => 'B', 'depth' => -1]]],
    'duplicate value' => [[['value' => 'a', 'label' => 'A', 'depth' => 0], ['value' => 'a', 'label' => 'B', 'depth' => 0]]],
    '2001 options' => [array_map(fn ($i) => ['value' => 'n'.$i, 'label' => 'N', 'depth' => 0], range(1, 2001))],
]);

it('accepts a valid option list and an empty one', function () {
    expect(fn () => TreeModel::assertOptions([]))->not->toThrow(InvalidArgumentException::class);
    expect(fn () => TreeModel::assertOptions([['value' => 'a', 'label' => 'A', 'depth' => 0], ['value' => 'b', 'label' => 'B', 'depth' => 1], ['value' => 'c', 'label' => 'C', 'depth' => 0]]))->not->toThrow(InvalidArgumentException::class);
});

it('resolves a closure once per request, lazily', function () {
    $calls = 0;
    $form = chForm();
    $tree = $form->tree('t', 'T')->nodes(function () use (&$calls) {
        $calls++;

        return chRows();
    });
    expect($calls)->toBe(0);
    $form->toSchema(Request::create('/'));
    $form->toSchema(Request::create('/'));
    expect($calls)->toBe(1)->and($tree->settings()['options'])->toHaveCount(5)->and($calls)->toBe(1);
});

it('throws a cycle found in a closure result when it is first needed', function () {
    $form = chForm();
    $form->tree('t', 'T')->nodes(fn () => [['id' => 1, 'name' => 'a', 'parent_id' => 2], ['id' => 2, 'name' => 'b', 'parent_id' => 1]]);
    expect(fn () => $form->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class, '1');
});

it('hands the client only the required rule for a tree', function () {
    $form = chForm();
    $form->tree('perms', 'P')->nodes(chRows())->required();
    foreach ($form->fields() as $path => $field) {
        expect(array_column(ClientRules::for($field, $path), 'rule'))->toBe(['required']);
    }
});

// ---- tree: saving in each mode --------------------------------------------------------------

it('stores only leaf ids in leaves mode, expanding a parent', function () {
    $record = ChRecord::create();
    chSave(chTreeForm('leaves'), $record, ['perms' => ['4', '1']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["2","3","5"]'));
    chSave(chTreeForm('leaves'), $record, ['perms' => ['5', '3']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["3","5"]'));
});

it('stores every fully checked node in all mode', function () {
    $record = ChRecord::create();
    chSave(chTreeForm('all'), $record, ['perms' => ['2', '3', '5']]);
    // B's only leaf is checked, so B is in too; the root A is in because both its leaves are.
    expect(chRaw($record->id))->toBe(jsonNorm('["1","2","3","4","5"]'));
    chSave(chTreeForm('all'), $record, ['perms' => ['4']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["4","5"]'));
    chSave(chTreeForm('all'), $record, ['perms' => ['2', '3']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["1","2","3"]'));
});

it('stores exactly the checked nodes in independent mode, in tree order', function () {
    $record = ChRecord::create();
    chSave(chTreeForm('independent'), $record, ['perms' => ['5', '1', '5']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["1","5"]'));
});

it('rejects an unknown id on write, before required is considered', function (string $mode) {
    $form = chTreeForm($mode);
    expect(array_keys(chErrors($form, ['perms' => ['1', 'ghost']])))->toBe(['perms']);
    $required = chForm();
    $required->tree('perms', 'P')->nodes(chRows())->required();
    $errors = chErrors($required, ['perms' => ['ghost']]);
    expect($errors['perms'])->toHaveCount(1)->and($errors['perms'][0])->not->toBe(chErrors($required, ['perms' => []])['perms'][0]);
    $record = ChRecord::create(['perms' => ['2']]);
    expect(fn () => chSave(chTreeForm($mode, $record), $record, ['perms' => ['ghost']]))->toThrow(ValidationException::class)
        ->and(chRaw($record->id))->toBe(jsonNorm('["2"]'));
})->with(['leaves', 'all', 'independent']);

it('rejects wrong shapes and non-string ids with a generic error', function (mixed $value) {
    expect(array_keys(chErrors(chTreeForm(), ['perms' => $value])))->toBe(['perms']);
})->with(['a string' => ['1,2'], 'a number' => [5], 'an object' => [(object) ['a' => '1']], 'integer ids' => [[1, 2]], 'nested' => [[['1']]], 'a map' => [['x' => '1']]]);

it('accepts null and an empty list, and requires at least one valid id when asked', function () {
    expect(chErrors(chTreeForm(), ['perms' => null]))->toBe([])->and(chErrors(chTreeForm(), ['perms' => []]))->toBe([]);
    $form = chForm();
    $form->tree('perms', 'P')->nodes(chRows())->required();
    foreach ([null, []] as $empty) {
        expect(array_keys(chErrors($form, ['perms' => $empty])))->toBe(['perms']);
    }
    expect(chErrors($form, ['perms' => ['2']]))->toBe([]);
});

it('saves an empty tree as an empty list', function () {
    $record = ChRecord::create(['perms' => ['2']]);
    chSave(chTreeForm(), $record, ['perms' => []]);
    expect(chRaw($record->id))->toBe(jsonNorm('[]'));
});

it('lets a writer see the canonical ids', function () {
    $record = ChRecord::create();
    $seen = null;
    $form = chForm($record);
    $form->tree('perms', 'P')->nodes(chRows())->saveUsing(function ($model, $value) use (&$seen) {
        $seen = $value;
    });
    chSave($form, $record, ['perms' => ['1']]);
    expect($seen)->toBe(['2', '3']);
});

// ---- tree: loading --------------------------------------------------------------------------

it('shows the canonical value of whatever was stored', function (string $mode, mixed $stored, array $expected) {
    $record = ChRecord::create(['perms' => $stored]);
    $form = chTreeForm($mode, $record);
    expect($form->toSchema(Request::create('/'))['values']['perms'])->toBe($expected);
})->with([
    'leaves: stored parent id' => ['leaves', ['1'], ['2', '3']],
    'leaves: a vanished id' => ['leaves', ['2', 'gone'], ['2']],
    'leaves: only vanished ids' => ['leaves', ['gone'], []],
    'leaves: unordered' => ['leaves', ['5', '2'], ['2', '5']],
    'all: parents added' => ['all', ['2', '3'], ['1', '2', '3']],
    'all: a parent id expands' => ['all', ['4'], ['4', '5']],
    'independent: kept as is' => ['independent', ['5', '1', 'gone'], ['1', '5']],
    'integer ids become strings' => ['leaves', [2, 5], ['2', '5']],
    'null' => ['leaves', null, []],
]);

it('accepts the legacy comma-joined string and a JSON string on read', function (?string $stored, array $expected) {
    $record = ChLegacyRecord::create(['legacy' => $stored]);
    $form = Form::make(ChLegacyRecord::class)->id('ch')->forRecord($record)->submitTo('put', '/ch')->urls(fn ($r) => ['edit' => '/ch/'.$r->id]);
    $form->tree('legacy', 'L')->nodes(chRows());
    expect($form->toSchema(Request::create('/'))['values']['legacy'])->toBe($expected);
})->with([
    'comma' => ['3,5', ['3', '5']],
    'comma with spaces and blanks' => [' 3 , ,5,', ['3', '5']],
    'comma with a parent' => ['4', ['5']],
    'json list' => ['["2","3"]', ['2', '3']],
    'json ints' => ['[2,3]', ['2', '3']],
    'empty' => ['', []],
    'null' => [null, []],
]);

it('treats a node whose children were all removed as a leaf', function () {
    $record = ChRecord::create(['perms' => ['1']]);
    $form = chForm($record);
    $form->tree('perms', 'P')->nodes([['id' => 1, 'name' => 'A', 'parent_id' => 0]]);
    expect($form->toSchema(Request::create('/'))['values']['perms'])->toBe(['1']);
    chSave($form, $record, ['perms' => ['1']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["1"]'));
});

// ---- tree: over HTTP ------------------------------------------------------------------------

it('stores, reloads and rejects over the resource routes', function () {
    $stored = $this->postJson('/admin/choices', ['values' => ['title' => 'T', 'perms' => ['1', '5']]])->assertOk();
    $id = $stored->json('id');
    expect(chRaw($id))->toBe(jsonNorm('["2","3","5"]'));
    $this->putJson("/admin/choices/$id", ['values' => ['perms' => ['2', 'ghost']]])->assertUnprocessable()->assertJsonValidationErrors(['perms']);
    expect(chRaw($id))->toBe(jsonNorm('["2","3","5"]'));
    $this->putJson("/admin/choices/$id", ['values' => ['perms' => 'x']])->assertUnprocessable()->assertJsonValidationErrors(['perms']);
    // Reading drops an id that has gone since, without crashing.
    DB::table('structural_choice_records')->where('id', $id)->update(['perms' => '["3","gone","1"]']);
    $edit = $this->get("/admin/choices/$id/edit", ['X-Brume-Form' => '1'])->assertOk();
    expect($edit->json('page.values.perms'))->toBe(['2', '3'])->and(JsonSchema::errors($edit->json(), 'PageEnvelope'))->toBe([]);
    $this->putJson("/admin/choices/$id", ['values' => ['perms' => $edit->json('page.values.perms')]])->assertOk();
    expect(chRaw($id))->toBe(jsonNorm('["2","3"]'));
});

it('ignores a tree a condition hides, and leaves its stored value alone', function () {
    $record = ChRecord::create(['title' => 'off', 'perms' => ['2']]);
    $form = chForm($record);
    $form->text('title');
    $form->tree('perms', 'P')->nodes(chRows())->required()->showWhen(Conditions::eq(Conditions::root('title'), 'on'));
    chSave($form, $record, ['title' => 'off', 'perms' => ['ghost']]);
    chSave($form, $record, ['title' => 'off', 'perms' => ['5']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["2"]'));
    expect(array_keys(chErrors($form, ['title' => 'on', 'perms' => []])))->toBe(['perms']);
});

it('saves trees inside json repeater rows with row error paths', function () {
    $record = ChRecord::create();
    $declare = function (Form $f) {
        $f->repeater('blocks', 'Blocks', function (Form $row) {
            $row->text('name');
            $row->tree('perms', 'P')->nodes(chRows());
            $row->tree('all', 'All')->nodes(chRows())->withParents();
        });
    };
    $form = chForm($record);
    $declare($form);
    chSave($form, $record, ['blocks' => [
        ['_brume' => ['key' => 'a'], 'name' => 'one', 'perms' => ['1'], 'all' => ['2', '3']],
        ['_brume' => ['key' => 'b'], 'name' => 'two', 'perms' => [], 'all' => []],
    ]]);
    expect(jsonKeysSorted(json_decode(chRaw($record->id, 'blocks'), true)))->toBe(jsonKeysSorted([
        ['_brume' => ['key' => 'a'], 'name' => 'one', 'perms' => ['2', '3'], 'all' => ['1', '2', '3']],
        ['_brume' => ['key' => 'b'], 'name' => 'two', 'perms' => [], 'all' => []],
    ]));
    $form = chForm($record->fresh());
    $declare($form);
    expect(array_keys(chErrors($form, ['blocks' => [['_brume' => ['key' => 'a'], 'name' => 'one', 'perms' => ['ghost'], 'all' => []]]])))->toBe(['blocks.0.perms']);
});

it('saves a tree and a listbox inside relation rows and reports the row path', function () {
    $record = ChRecord::create();
    $row = $record->rows()->create(['name' => 'old', 'notes' => ['2'], 'meta' => ['a']]);
    $declare = function (Form $f) {
        $f->repeater('rows', 'Rows', function (Form $r) {
            $r->text('name');
            $r->tree('notes', 'Tree')->nodes(chRows());
            $r->listbox('meta', 'Meta')->options(['a' => 'A', 'b' => 'B']);
        })->relation('rows');
    };
    $form = chForm($record);
    $declare($form);
    $shown = $form->toSchema(Request::create('/'))['values']['rows'];
    expect($shown[0]['notes'])->toBe(['2'])->and($shown[0]['meta'])->toBe(['a']);
    chSave($form, $record, ['rows' => [
        ['_brume' => ['key' => 'record:'.$row->id, 'id' => (string) $row->id], 'name' => 'old', 'notes' => ['1'], 'meta' => ['b']],
        ['_brume' => ['key' => 'new'], 'name' => 'new', 'notes' => [], 'meta' => []],
    ]]);
    $raw = DB::table('structural_rows')->orderBy('id')->get(['notes', 'meta'])->map(fn ($r) => [jsonNorm($r->notes), jsonNorm($r->meta)])->all();
    expect($raw)->toBe([['["2","3"]', '["b"]'], ['[]', '[]']]);
    $form = chForm($record->fresh());
    $declare($form);
    $bad = [['_brume' => ['key' => 'record:'.$row->id, 'id' => (string) $row->id], 'name' => 'old', 'notes' => ['ghost'], 'meta' => ['zzz']]];
    try {
        chSave($form, $record, ['rows' => $bad]);
        $this->fail('expected a 422');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain('rows.0.notes')->toContain('rows.0.meta.0');
    }
});

// ---- tree: conditions and declarations ------------------------------------------------------

it('evaluates empty on a tree as canonical, and refuses other operators', function () {
    $form = chForm();
    $form->tree('perms', 'P')->nodes(chRows());
    $form->text('plain')->showWhen(Conditions::empty(Conditions::root('perms')));
    $shown = fn (array $values) => array_key_exists('plain', FormValidator::validate($form, $values + ['plain' => 'P']));
    expect($shown(['perms' => null]))->toBeTrue()->and($shown(['perms' => []]))->toBeTrue()->and($shown(['perms' => ['2']]))->toBeFalse();
    $bad = chForm()->submitTo('post', '/ch');
    $bad->tree('perms', 'P')->nodes(chRows());
    $bad->text('plain')->showWhen(Conditions::eq(Conditions::root('perms'), 'x'));
    expect(fn () => $bad->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class, 'Only an empty condition can test a tree field');
});

it('keeps listbox, tree and remote autocomplete out of plain forms, and lets static autocomplete in', function () {
    $listbox = fn (Form $form) => $form->listbox('a', 'A')->options(['x' => 'X']);
    $tree = fn (Form $form) => $form->tree('a', 'A')->nodes(chRows());
    $remote = fn (Form $form) => $form->autocomplete('a', 'A')->remote(OptionSource::make(CellItem::class)->label('customer'));
    foreach ([$listbox, $tree, $remote] as $fields) {
        expect(fn () => Grid::make(CellItem::class)->quickCreate($fields)->quickForm())->toThrow(InvalidArgumentException::class)
            ->and(fn () => Action::make('bad', 'Bad')->form($fields))->toThrow(InvalidArgumentException::class)
            ->and(fn () => Form::make(ChRecord::class)->image('file')->extra($fields))->toThrow(InvalidArgumentException::class);
    }
    $static = fn (Form $form) => $form->autocomplete('a', 'A')->options(['x']);
    expect(Action::make('ok', 'Ok')->form($static))->toBeInstanceOf(Action::class);
    // A plain multipleSelect stays plain.
    expect(Action::make('ok', 'Ok')->form(fn (Form $form) => $form->multipleSelect('a', 'A')->options(['x' => 'X'])))->toBeInstanceOf(Action::class);
    // Appended at the END of the plain list: the existing entries keep their indexes. The list is a
    // literal inside Form::plainFields() with no accessor, so the source text is the only place to
    // pin its order (the client's `plainFields` entries are referenced by index).
    $source = file_get_contents(__DIR__.'/../../../src/Form/Form.php');
    expect($source)->toContain("'range', 'timeRange', 'autocomplete']");
});

// ---- listbox --------------------------------------------------------------------------------

it('serializes a listbox as a multipleSelect with the listbox appearance', function () {
    $form = chForm();
    $form->listbox('picks', 'Picks')->options(['a' => 'Alpha', 'b' => ['Beta', 1]])->max(2)->required();
    $form->multipleSelect('plain', 'Plain')->options(['a' => 'A']);
    $nodes = chNodes($form);
    expect($nodes[0])->toMatchArray(['type' => 'multipleSelect', 'appearance' => 'listbox', 'max' => 2, 'required' => true])
        ->and($nodes[0]['options'])->toBe([['value' => 'a', 'label' => 'Alpha'], ['value' => 'b', 'label' => 'Beta', 'depth' => 1]])
        ->and($nodes[0])->not->toHaveKey('remote')
        ->and($nodes[1])->not->toHaveKey('appearance');
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
});

it('refuses mixed sources, exclusions and a bad max on a listbox', function (Closure $declare) {
    expect($declare)->toThrow(InvalidArgumentException::class);
})->with([
    'options before remote' => [fn () => Form::make(ChRecord::class)->listbox('a', 'A')->options(['1' => 'One'])->remote(OptionSource::make(CellItem::class)->label('customer'))],
    'empty options before remote' => [fn () => Form::make(ChRecord::class)->listbox('a', 'A')->options([])->remote(OptionSource::make(CellItem::class)->label('customer'))],
    'options after remote' => [fn () => Form::make(ChRecord::class)->listbox('a', 'A')->remote(OptionSource::make(CellItem::class)->label('customer'))->options([])],
    'exclusions' => [fn () => Form::make(ChRecord::class)->listbox('a', 'A')->excludeSelectedIn([ConditionPath::root('b')])],
    'max 0' => [fn () => Form::make(ChRecord::class)->listbox('a', 'A')->max(0)],
]);

it('validates every listbox value against the options and the max', function () {
    $record = ChRecord::create();
    $form = chForm($record);
    $form->listbox('picks', 'Picks')->options(['a' => 'Alpha', 'b' => 'Beta', 'c' => 'Gamma'])->max(2);
    expect(array_keys(chErrors($form, ['picks' => ['a', 'zzz']])))->toBe(['picks.1'])
        ->and(array_keys(chErrors($form, ['picks' => ['a', 'b', 'c']])))->toBe(['picks'])
        ->and(array_keys(chErrors($form, ['picks' => 'a'])))->toBe(['picks'])
        ->and(chErrors($form, ['picks' => ['c', 'a']]))->toBe([]);
    chSave($form, $record, ['picks' => ['c', 'a']]);
    expect(chRaw($record->id, 'picks'))->toBe(jsonNorm('["c","a"]'));
    $this->putJson("/admin/choices/{$record->id}", ['values' => ['picks' => ['a', 'nope']]])->assertUnprocessable()->assertJsonValidationErrors(['picks.1']);
    expect(chRaw($record->id, 'picks'))->toBe(jsonNorm('["c","a"]'));
});

it('requires a listbox selection when asked', function () {
    $form = chForm();
    $form->listbox('picks', 'Picks')->options(['a' => 'A'])->required();
    expect(array_keys(chErrors($form, ['picks' => []])))->toBe(['picks'])->and(chErrors($form, ['picks' => ['a']]))->toBe([]);
});

it('saves a listbox inside a json repeater row', function () {
    $record = ChRecord::create();
    $form = chForm($record);
    $form->repeater('blocks', 'Blocks', function (Form $row) {
        $row->listbox('picks', 'Picks')->options(['a' => 'A', 'b' => 'B']);
    });
    chSave($form, $record, ['blocks' => [['_brume' => ['key' => 'a'], 'picks' => ['b']]]]);
    expect(json_decode(chRaw($record->id, 'blocks'), true)[0]['picks'])->toBe(['b']);
    expect(array_keys(chErrors($form, ['blocks' => [['_brume' => ['key' => 'a'], 'picks' => ['x']]]])))->toBe(['blocks.0.picks.0']);
});

// ---- autocomplete ---------------------------------------------------------------------------

it('serializes an autocomplete with static suggestions or a remote source', function () {
    $form = chForm()->submitTo('put', '/ch')->optionsUrl('/ch/_brume/form-options');
    $form->autocomplete('nick', 'Nick')->options(['ann', 'bob'])->minLength(2)->maxLength(10)->placeholder('Type');
    $form->autocomplete('city', 'City')->remote(OptionSource::make(CellItem::class)->label('customer'));
    $nodes = chNodes($form);
    expect($nodes[0])->toMatchArray(['type' => 'autocomplete', 'options' => ['ann', 'bob'], 'minLength' => 2, 'maxLength' => 10, 'placeholder' => 'Type'])
        ->and($nodes[1])->not->toHaveKey('options')
        ->and($nodes[1]['remote']['url'])->toBe('/ch/_brume/form-options?field=city');
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
});

it('refuses impossible autocomplete declarations', function (Closure $declare) {
    expect($declare)->toThrow(InvalidArgumentException::class);
})->with([
    '501 suggestions' => [fn () => Form::make(ChRecord::class)->autocomplete('a', 'A')->options(array_map(fn ($i) => 's'.$i, range(1, 501)))],
    'a non-string suggestion' => [fn () => Form::make(ChRecord::class)->autocomplete('a', 'A')->options(['x', 5])],
    'remote after options' => [fn () => Form::make(ChRecord::class)->autocomplete('a', 'A')->options(['x'])->remote(OptionSource::make(CellItem::class)->label('customer'))],
    'options after remote' => [fn () => Form::make(ChRecord::class)->autocomplete('a', 'A')->remote(OptionSource::make(CellItem::class)->label('customer'))->options(['x'])],
]);

it('accepts 500 suggestions', function () {
    $form = chForm();
    $form->autocomplete('a', 'A')->options(array_map(fn ($i) => 's'.$i, range(1, 500)));
    expect(chNodes($form)[0]['options'])->toHaveCount(500);
});

it('resolves closure suggestions lazily and once', function () {
    $calls = 0;
    $form = chForm();
    $form->autocomplete('a', 'A')->options(function () use (&$calls) {
        $calls++;

        return ['x', 'y'];
    });
    expect($calls)->toBe(0);
    $form->toSchema(Request::create('/'));
    $form->toSchema(Request::create('/'));
    expect($calls)->toBe(1)->and(chNodes($form)[0]['options'])->toBe(['x', 'y']);
});

it('saves free text that matches no suggestion, and respects maxLength', function () {
    $record = ChRecord::create();
    $form = chForm($record);
    $form->autocomplete('nick', 'Nick')->options(['ann', 'bob'])->maxLength(10);
    chSave($form, $record, ['nick' => 'Zed 注音']);
    expect(chRaw($record->id, 'nick'))->toBe('Zed 注音');
    expect(array_keys(chErrors($form, ['nick' => str_repeat('x', 11)])))->toBe(['nick'])
        ->and(chErrors($form, ['nick' => str_repeat('注', 10)]))->toBe([]);
    chSave($form, $record, ['nick' => null]);
    expect(chRaw($record->id, 'nick'))->toBeNull();
    $this->putJson("/admin/choices/{$record->id}", ['values' => ['nick' => 'free text']])->assertOk();
    $this->putJson("/admin/choices/{$record->id}", ['values' => ['nick' => str_repeat('y', 11)]])->assertUnprocessable()->assertJsonValidationErrors(['nick']);
});

it('treats a whitespace-only autocomplete as empty for required, like text', function () {
    $form = chForm();
    $form->autocomplete('nick', 'Nick')->options(['a'])->required();
    expect(array_keys(chErrors($form, ['nick' => null])))->toBe(['nick'])->and(chErrors($form, ['nick' => 'a b']))->toBe([]);
});

it('works as a plain field of an action form', function () {
    $action = Action::make('go', 'Go')->form(fn (Form $form) => $form->autocomplete('who', 'Who')->options(['ann'])->maxLength(5)->required());
    $request = fn (array $input) => Request::create('/', 'POST', ['input' => $input]);
    expect($action->validateInput($request(['who' => 'zed']), null))->toBe(['who' => 'zed']);
    expect(fn () => $action->validateInput($request(['who' => 'toolong']), null))->toThrow(ValidationException::class)
        ->and(fn () => $action->validateInput($request([]), null))->toThrow(ValidationException::class);
});

it('serves remote suggestions through the existing options endpoint', function () {
    $record = ChRecord::create();
    CellItem::create(['shop_id' => 1, 'customer' => 'Alder']);
    CellItem::create(['shop_id' => 1, 'customer' => 'Birch']);
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('remote-choices', ChRemoteResource::class));
    Route::getRoutes()->refreshNameLookups();
    $page = $this->get("/admin/remote-choices/{$record->id}/edit", ['X-Brume-Form' => '1'])->assertOk();
    $field = collect($page->json('page.form.nodes'))->pluck('field')->firstWhere('name', 'city');
    expect($field['type'])->toBe('autocomplete')->and($field)->not->toHaveKey('options');
    $answer = $this->getJson($field['remote']['url'].'&q=Bir')->assertOk()->json('data');
    expect(array_column($answer, 'label'))->toBe(['Birch']);
    // The value itself is never restricted to a suggestion.
    $this->putJson("/admin/remote-choices/{$record->id}", ['values' => ['city' => 'Nowhere']])->assertOk();
    expect(chRaw($record->id, 'nick'))->toBe('Nowhere');
});

class ChRemoteResource extends Resource
{
    protected string $model = ChRecord::class;

    protected string $name = 'Remote choice';

    protected function grid(Grid $grid): void
    {
        $grid->column('title')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('title');
        $form->autocomplete('city', 'City')->attribute('nick')->remote(OptionSource::make(CellItem::class)->label('customer'));
        $form->autocomplete('town', 'Town')->attribute('legacy')->remote(
            OptionSource::make(fn (OptionContext $c) => CellItem::where('customer', $c->dependencies['name']))->label('customer'),
            ['name' => ConditionPath::root('title')],
        );
    }
}

it('saves autocomplete inside a json repeater row', function () {
    $record = ChRecord::create();
    $form = chForm($record);
    $form->repeater('blocks', 'Blocks', fn (Form $row) => $row->autocomplete('who', 'Who')->options(['ann'])->maxLength(4));
    chSave($form, $record, ['blocks' => [['_brume' => ['key' => 'a'], 'who' => 'free']]]);
    expect(json_decode(chRaw($record->id, 'blocks'), true)[0]['who'])->toBe('free');
    expect(array_keys(chErrors($form, ['blocks' => [['_brume' => ['key' => 'a'], 'who' => 'toolong']]])))->toBe(['blocks.0.who']);
});

it('lets autocomplete be a condition operand like text', function () {
    $form = chForm();
    $form->autocomplete('nick', 'Nick')->options(['ann']);
    $form->text('title')->showWhen(Conditions::eq(Conditions::root('nick'), 'ann'));
    expect(array_key_exists('title', FormValidator::validate($form, ['nick' => 'ann', 'title' => 'T'])))->toBeTrue()
        ->and(array_key_exists('title', FormValidator::validate($form, ['nick' => 'bob', 'title' => 'T'])))->toBeFalse();
    new DeclarationRegistry($form->fields(), new ChRecord);
});

// ---- messages -------------------------------------------------------------------------------

it('localises the unknown-id message in every language', function (string $locale, string $expected) {
    app()->setLocale($locale);
    $errors = chErrors(chTreeForm(), ['perms' => ['ghost']]);
    expect($errors['perms'][0])->toBe($expected)->and($errors['perms'][0])->not->toContain('brume::');
})->with([['en', 'Choose only items from the tree'], ['zh_TW', '只能選擇樹中的項目'], ['zh_CN', '只能选择树中的项目']]);

it('answers the options endpoint for a remote autocomplete with its dependsOn value', function () {
    $record = ChRecord::create();
    CellItem::create(['shop_id' => 1, 'customer' => 'Alder']);
    CellItem::create(['shop_id' => 1, 'customer' => 'Birch']);
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('remote-choices', ChRemoteResource::class));
    Route::getRoutes()->refreshNameLookups();
    $page = $this->get("/admin/remote-choices/{$record->id}/edit", ['X-Brume-Form' => '1'])->assertOk();
    $field = collect($page->json('page.form.nodes'))->pluck('field')->firstWhere('name', 'town');
    expect($field['remote']['dependsOn'])->toBe(['name' => ['scope' => 'root', 'path' => 'title']]);
    $answer = $this->getJson($field['remote']['url'].'&'.http_build_query(['depends' => json_encode(['name' => 'Birch'])]))->assertOk()->json('data');
    expect(array_column($answer, 'label'))->toBe(['Birch']);
    $this->getJson($field['remote']['url'].'&depends=[]')->assertUnprocessable();
});

it('saves free text that is no source key from a remote autocomplete in json and relation rows', function () {
    CellItem::create(['shop_id' => 1, 'customer' => 'Alder']);
    $source = fn () => OptionSource::make(CellItem::class)->label('customer');
    $record = ChRecord::create();
    $form = chForm($record);
    $form->repeater('blocks', 'Blocks', fn (Form $row) => $row->autocomplete('city', 'City')->remote($source()));
    chSave($form, $record, ['blocks' => [['_brume' => ['key' => 'a'], 'city' => 'Nowhere']]]);
    expect(json_decode(chRaw($record->id, 'blocks'), true)[0]['city'])->toBe('Nowhere');
    $row = $record->rows()->create(['name' => 'old']);
    $form = chForm($record->fresh());
    $form->repeater('rows', 'Rows', fn (Form $r) => $r->autocomplete('name', 'Name')->remote($source()))->relation('rows');
    chSave($form, $record, ['rows' => [
        ['_brume' => ['key' => 'record:'.$row->id, 'id' => (string) $row->id], 'name' => 'Nowhere'],
        ['_brume' => ['key' => 'new'], 'name' => 'Elsewhere 注音'],
    ]]);
    expect(DB::table('structural_rows')->orderBy('id')->pluck('name')->all())->toBe(['Nowhere', 'Elsewhere 注音']);
});

it('keeps an id with surrounding spaces exact in a JSON list, and trims only legacy comma pieces', function () {
    $options = [['id' => ' a', 'name' => 'Spaced', 'parent_id' => 0], ['id' => 'b', 'name' => 'B', 'parent_id' => 0]];
    $record = ChRecord::create(['perms' => [' a']]);
    $form = chForm($record);
    $form->tree('perms', 'P')->nodes($options);
    expect($form->toSchema(Request::create('/'))['values']['perms'])->toBe([' a']);
    chSave($form, $record, ['perms' => [' a']]);
    expect(chRaw($record->id))->toBe(jsonNorm('[" a"]'));
    // The legacy comma-joined string is trimmed with jsTrim, piece by piece.
    $legacy = ChLegacyRecord::create(['legacy' => " b ,\u{A0}\u{FEFF}b\u{3000}"]);
    $form = Form::make(ChLegacyRecord::class)->id('ch')->forRecord($legacy)->submitTo('put', '/ch')->urls(fn ($r) => ['edit' => '/ch/'.$r->id]);
    $form->tree('legacy', 'L')->nodes($options);
    expect($form->toSchema(Request::create('/'))['values']['legacy'])->toBe(['b']);
});

it('reads a generator once and does not care about setter order', function () {
    $reads = 0;
    $generator = (function () use (&$reads) {
        $reads++;
        yield ['code' => 'x', 'label' => 'X', 'up' => null];
        yield ['code' => 'y', 'label' => 'Y', 'up' => 'x'];
    })();
    $form = chForm();
    // The default column names (`id`, `name`, `parent_id`) match none of these rows, so the tree only
    // builds if the column setters called after nodes() are applied before the first read.
    $tree = $form->tree('t', 'T')->nodes($generator)->rootParentId(null)->parentColumn('up')->titleColumn('label')->idColumn('code');
    expect(array_column(chNodes($form)[0]['options'], 'value'))->toBe(['x', 'y'])->and($reads)->toBe(1);
    expect(array_column($tree->settings()['options'], 'value'))->toBe(['x', 'y']);
    // Setters before nodes() work too, and a half-configured declaration does not throw.
    $form = chForm();
    $form->tree('u', 'U')->idColumn('code')->titleColumn('label')->parentColumn('up')->rootParentId(null)->nodes([['code' => 'p', 'label' => 'P', 'up' => null]]);
    expect(array_column(chNodes($form)[0]['options'], 'value'))->toBe(['p']);
    $form = chForm();
    $form->tree('v', 'V')->nodes([['code' => 'p', 'label' => 'P', 'up' => null], ['code' => 'q', 'label' => 'Q', 'up' => null]])->idColumn('code');
    expect(array_column(chNodes($form)[0]['options'], 'value'))->toBe(['p', 'q']);
});

it('requires a tree whose value canonicalises to empty', function () {
    // Every leaf of D is locked (D is disabled), so its id expands to nothing.
    $rows = [['id' => 'd', 'name' => 'D', 'parent_id' => 0, 'off' => 1], ['id' => 'd1', 'name' => 'D1', 'parent_id' => 'd'], ['id' => 'k', 'name' => 'K', 'parent_id' => 0]];
    $form = chForm();
    $form->tree('perms', 'P')->nodes($rows)->disabledColumn('off')->required();
    expect(array_keys(chErrors($form, ['perms' => ['d']])))->toBe(['perms'])
        ->and(chErrors($form, ['perms' => ['k']]))->toBe([]);
});

it('handles a disabled node as the canonical rules say, through the saver', function () {
    $rows = [['id' => 'd', 'name' => 'D', 'parent_id' => 0, 'off' => 1], ['id' => 'd1', 'name' => 'D1', 'parent_id' => 'd'], ['id' => 'k', 'name' => 'K', 'parent_id' => 0], ['id' => 'k1', 'name' => 'K1', 'parent_id' => 'k', 'off' => 1], ['id' => 'k2', 'name' => 'K2', 'parent_id' => 'k']];
    $record = ChRecord::create(['perms' => ['d1']]);
    $make = function (string $mode) use ($rows, $record) {
        $form = chForm($record->fresh());
        $tree = $form->tree('perms', 'P')->nodes($rows)->disabledColumn('off');
        $mode === 'all' ? $tree->withParents() : null;

        return $form;
    };
    $nodes = chNodes($make('leaves'))[0]['options'];
    expect(array_values(array_filter($nodes, fn ($o) => $o['disabled'] ?? false)))->toHaveCount(2)->and($nodes[0])->toBe(['value' => 'd', 'label' => 'D', 'depth' => 0, 'disabled' => true]);
    // A locked leaf already stored stays; a parent never newly selects a locked leaf.
    $form = $make('leaves');
    chSave($form, $record, ['perms' => ['d1', 'k']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["d1","k2"]'));
    expect($make('leaves')->toSchema(Request::create('/'))['values']['perms'])->toBe(['d1', 'k2']);
    // In all mode K lacks its locked leaf, so it is not kept; D's leaf is present and locked.
    chSave($make('all'), $record, ['perms' => ['d1', 'k2']]);
    expect(chRaw($record->id))->toBe(jsonNorm('["d","d1","k2"]'));
});

it('rejects a text length on a listbox and a tree', function () {
    $form = chForm();
    $listbox = $form->listbox('l', 'L')->options(['a' => 'A']);
    $tree = $form->tree('t', 'T');
    foreach ([$listbox, $tree] as $field) {
        expect(fn () => $field->minLength(1))->toThrow(LogicException::class)
            ->and(fn () => $field->maxLength(5))->toThrow(LogicException::class);
    }
    expect(chNodes($form)[0])->not->toHaveKey('maxLength')->not->toHaveKey('minLength');
});
