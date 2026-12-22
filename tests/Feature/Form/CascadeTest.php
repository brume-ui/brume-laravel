<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Form\FormValidator;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Page\Page;
use Brume\Resource\HasDetail;
use Brume\Resource\Resource;
use Brume\Resource\ShowsDetail;
use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Text;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

enum CasKind: string
{
    case A = 'a';
    case B = 'b';
}

class CasRecord extends Model
{
    protected $table = 'cascade_records';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['flag' => 'boolean', 'settings' => 'array', 'labels' => 'array', 'picks' => 'array', 'blocks' => 'array'];

    public function rows()
    {
        return $this->hasMany(CasRow::class, 'record_id');
    }
}

class CasRow extends Model
{
    protected $table = 'cascade_rows';

    protected $guarded = [];

    public $timestamps = false;
}

class CasResource extends Resource
{
    public static ?Closure $declare = null;

    protected string $model = CasRecord::class;

    protected string $name = 'Cascade';

    protected function grid(Grid $grid): void
    {
        $grid->column('kind')->primary();
    }

    protected function form(Form $form): void
    {
        (self::$declare)($form);
    }
}

function casForm(): Form
{
    return Form::make(CasRecord::class)->id('cas')->name('Cascade')->submitTo('post', '/cas');
}

function casNodes(Form $form): array
{
    return $form->toSchema(Request::create('/'))['form']['nodes'];
}

function casAssertValid(Form $form): void
{
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))], 'PageEnvelope'))->toBe([]);
}

/** @return array<string, array> field name => showWhen, over every field node at any depth. */
function casShowWhen(array $nodes): array
{
    $found = [];
    foreach ($nodes as $node) {
        if ($node['type'] === 'field') {
            $found[$node['field']['name']] = $node['field']['showWhen'] ?? null;
        }
        foreach ($node['children'] ?? [] as $child) {
            $found += casShowWhen([$child]);
        }
        foreach ($node['columns'] ?? [] as $column) {
            $found += casShowWhen($column['children']);
        }
    }

    return $found;
}

function casEq(string $path, mixed $value, string $scope = 'root'): array
{
    return ['op' => 'eq', 'field' => ['scope' => $scope, 'path' => $path], 'value' => $value];
}

function casRaw(int $id, string $column): mixed
{
    $value = DB::table('cascade_records')->where('id', $id)->value($column);

    return is_string($value) && in_array($column, ['settings', 'labels', 'picks', 'blocks'], true) ? json_decode($value, true) : $value;
}

function casResource(Closure $declare): void
{
    CasResource::$declare = $declare;
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('cascade', CasResource::class));
    Route::getRoutes()->refreshNameLookups();
});

// ---- schema ---------------------------------------------------------------------------------

it('wraps a branch in one group and puts the condition on every field', function () {
    $form = casForm();
    $form->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', function (Form $f) {
        $f->text('a_text');
        $f->text('b_text')->showWhen(Conditions::eq(Conditions::root('c_text'), 'x'));
    });
    $form->text('c_text');
    $nodes = casNodes($form);
    expect($nodes)->toHaveCount(3)
        ->and($nodes[1])->toMatchArray(['type' => 'group', 'showWhen' => casEq('kind', 'a')])
        ->and($nodes[1]['children'])->toHaveCount(2)
        ->and(casShowWhen($nodes))->toBe([
            'kind' => null,
            'a_text' => casEq('kind', 'a'),
            // AND-ed with its own condition; the branch condition comes first.
            'b_text' => ['op' => 'all', 'conditions' => [casEq('kind', 'a'), casEq('c_text', 'x')]],
            'c_text' => null,
        ]);
    casAssertValid($form);
});

it('chains three branches on one select', function () {
    $form = casForm();
    $form->radio('kind')->options(['a' => 'A', 'b' => 'B', 'c' => 'C'])
        ->when('a', fn (Form $f) => $f->text('a_text'))
        ->when('!=', 'a', fn (Form $f) => $f->text('b_text'))
        ->when('in', ['b', 'c'], fn (Form $f) => $f->text('c_text'));
    $nodes = casNodes($form);
    expect(array_column($nodes, 'type'))->toBe(['field', 'group', 'group', 'group'])
        ->and(casShowWhen($nodes))->toBe([
            'kind' => null,
            'a_text' => casEq('kind', 'a'),
            'b_text' => ['op' => 'ne', 'field' => ['scope' => 'root', 'path' => 'kind'], 'value' => 'a'],
            'c_text' => ['op' => 'in', 'field' => ['scope' => 'root', 'path' => 'kind'], 'values' => ['b', 'c']],
        ]);
    casAssertValid($form);
});

it('supports notIn, a switch and enum or integer operands canonicalised like the value', function () {
    $form = casForm();
    $form->select('kind')->options(['0' => 'zero', 'a' => 'A', 'b' => 'B'])
        ->when(0, fn (Form $f) => $f->text('a_text'))
        ->when(CasKind::A, fn (Form $f) => $f->text('b_text'))
        ->when('notIn', [CasKind::A, 0, 'b'], fn (Form $f) => $f->text('c_text'));
    $form->switch('flag')->when(true, fn (Form $f) => $f->text('extra'));
    $show = casShowWhen(casNodes($form));
    expect($show['a_text'])->toBe(casEq('kind', '0'))
        ->and($show['b_text'])->toBe(casEq('kind', 'a'))
        ->and($show['c_text'])->toBe(['op' => 'not', 'condition' => ['op' => 'in', 'field' => ['scope' => 'root', 'path' => 'kind'], 'values' => ['a', '0', 'b']]])
        ->and($show['extra'])->toBe(casEq('flag', true));
    casAssertValid($form);
});

it('composes nested branches with all and keeps the group conditions in step', function () {
    $form = casForm();
    $form->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', function (Form $f) {
        $f->switch('flag')->when(true, fn (Form $g) => $g->text('a_text'));
        $f->text('b_text');
    });
    $nodes = casNodes($form);
    $outer = casEq('kind', 'a');
    $inner = casEq('flag', true);
    $both = ['op' => 'all', 'conditions' => [$outer, $inner]];
    expect(casShowWhen($nodes))->toBe(['kind' => null, 'flag' => $outer, 'a_text' => $both, 'b_text' => $outer])
        ->and($nodes[1]['showWhen'])->toBe($outer)
        ->and($nodes[1]['children'][1])->toMatchArray(['type' => 'group', 'showWhen' => $both]);
    casAssertValid($form);
});

it('gates a branch on the branch conditions the source sits in too', function () {
    $form = casForm();
    $b = null;
    $form->select('a')->options(['x' => 'X'])->when('x', function (Form $f) use (&$b) {
        $b = $f->select('b')->options(['y' => 'Y']);
    });
    $c = null;
    $b->when('y', function (Form $f) use (&$c) {
        $c = $f->select('c')->options(['z' => 'Z']);
    });
    $c->when('z', fn (Form $f) => $f->text('deep'));
    $nodes = casNodes($form);
    $a = casEq('a', 'x');
    $flat = fn (array ...$terms) => ['op' => 'all', 'conditions' => $terms];
    expect(casShowWhen($nodes))->toMatchArray([
        'b' => $a,
        'c' => $flat($a, casEq('b', 'y')),
        'deep' => $flat($a, casEq('b', 'y'), casEq('c', 'z')),
    ]);
    casAssertValid($form);
});

it('puts a condition on a fieldset inside a branch and keeps a branch inside a fieldset', function () {
    $form = casForm();
    $form->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', function (Form $f) {
        $f->fieldset('Inside', function (Form $g) {
            $g->text('a_text');
            $g->row(fn (Form $r) => $r->text('b_text')->width(6));
        })->collapsed();
        $f->section('S', fn (Form $g) => $g->text('c_text'));
    });
    $nodes = casNodes($form);
    expect($nodes[1]['type'])->toBe('group')
        ->and($nodes[1]['children'][0])->toMatchArray(['type' => 'fieldset', 'collapsed' => true])
        ->and($nodes[1]['children'][0])->not->toHaveKey('showWhen')
        ->and(casShowWhen($nodes))->toBe(['kind' => null, 'a_text' => casEq('kind', 'a'), 'b_text' => casEq('kind', 'a'), 'c_text' => casEq('kind', 'a')]);
    casAssertValid($form);

    $form = casForm();
    $form->fieldset('Outer', function (Form $f) {
        $f->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('b', fn (Form $g) => $g->text('b_text'));
    });
    $nodes = casNodes($form);
    expect($nodes[0]['type'])->toBe('fieldset')
        ->and($nodes[0]['children'][1])->toMatchArray(['type' => 'group', 'showWhen' => casEq('kind', 'b')])
        ->and(casShowWhen($nodes)['b_text'])->toBe(casEq('kind', 'b'));
    casAssertValid($form);
});

it('adds the fields to a row directly, without a group', function () {
    $form = casForm();
    $form->row(function (Form $r) {
        $r->select('kind')->options(['a' => 'A', 'b' => 'B'])->width(4)->when('a', function (Form $g) {
            $g->text('a_text')->width(4);
            $g->text('b_text')->width(4);
        });
    });
    $nodes = casNodes($form);
    expect($nodes)->toHaveCount(1)
        ->and($nodes[0]['type'])->toBe('row')
        ->and(array_column($nodes[0]['children'], 'type'))->toBe(['field', 'field', 'field'])
        ->and(casShowWhen($nodes))->toBe(['kind' => null, 'a_text' => casEq('kind', 'a'), 'b_text' => casEq('kind', 'a')]);
    casAssertValid($form);
});

it('uses the row scope inside a repeater and the full path inside embeds', function () {
    $form = casForm();
    $form->repeater('blocks', 'Blocks', function (Form $row) {
        $row->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', fn (Form $f) => $f->text('a_text'));
    });
    $field = casNodes($form)[0]['field'];
    expect(casShowWhen($field['nodes']))->toBe(['kind' => null, 'a_text' => casEq('kind', 'a', 'row')]);
    casAssertValid($form);

    $form = casForm();
    $form->embeds('settings', 'Settings', function (Form $e) {
        $e->select('kind')->options(['a' => 'A'])->when('a', fn (Form $f) => $f->text('a_text'));
    });
    expect(casShowWhen(casNodes($form)))->toBe(['kind' => null, 'a_text' => casEq('settings.kind', 'a')]);
    casAssertValid($form);
});

it('puts the outer condition on a repeater declared in a branch, not on its rows', function () {
    $form = casForm();
    $form->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', function (Form $f) {
        $f->repeater('blocks', 'Blocks', fn (Form $row) => $row->text('a_text'));
    });
    $nodes = casNodes($form);
    $repeater = $nodes[1]['children'][0]['field'];
    expect($repeater['showWhen'])->toBe(casEq('kind', 'a'))
        ->and(casShowWhen($repeater['nodes']))->toBe(['a_text' => null]);
    casAssertValid($form);
});

it('flattens a branch in a table row to plain columns that carry the condition', function () {
    $form = casForm();
    $form->table('blocks', 'Blocks', function (Form $row) {
        $row->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', function (Form $f) {
            $f->text('a_text');
            $f->switch('flag')->when(true, fn (Form $g) => $g->text('b_text'));
        });
    });
    $field = casNodes($form)[0]['field'];
    expect(array_column($field['nodes'], 'type'))->toBe(['field', 'field', 'field', 'field'])
        ->and(casShowWhen($field['nodes']))->toBe([
            'kind' => null,
            'a_text' => casEq('kind', 'a', 'row'),
            'flag' => casEq('kind', 'a', 'row'),
            'b_text' => ['op' => 'all', 'conditions' => [casEq('kind', 'a', 'row'), casEq('flag', true, 'row')]],
        ]);
    casAssertValid($form);
    // table() applied after the rows were declared flattens them too.
    $later = casForm();
    $later->array('blocks', 'Blocks', fn (Form $row) => $row->select('kind')->options(['a' => 'A'])->when('a', fn (Form $f) => $f->text('a_text')))->table();
    expect(array_column(casNodes($later)[0]['field']['nodes'], 'type'))->toBe(['field', 'field']);
    // A section or fieldset in the branch stays refused in a table.
    expect(fn () => casForm()->table('t', 'T', fn (Form $row) => $row->select('kind')->when('a', fn (Form $f) => $f->fieldset('F', fn (Form $g) => $g->text('a_text')))))->toThrow(InvalidArgumentException::class);
});

it('keeps the same form declaration after a clone', function () {
    $form = casForm();
    $form->select('kind')->options(['a' => 'A'])->when('a', fn (Form $f) => $f->text('a_text'));
    expect(casShowWhen(casNodes(clone $form)))->toBe(casShowWhen(casNodes($form)));
});

// ---- declaration errors ---------------------------------------------------------------------

it('does not offer when() on other fields, and refuses it on a multiple select', function () {
    $form = casForm();
    expect(method_exists($form->text('x'), 'when'))->toBeFalse()
        ->and(method_exists($form->number('n'), 'when'))->toBeFalse();
    expect(fn () => $form->checkbox('y')->when('a', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class);
    expect(fn () => $form->multipleSelect('m')->when('a', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class, 'single select');
    expect(fn () => $form->tags('t')->when('a', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class);
});

it('refuses unsupported operators with a pointer to showWhen', function (string $operator) {
    $form = casForm();
    expect(fn () => $form->select('kind')->when($operator, 1, fn (Form $f) => $f->text('a_text')))
        ->toThrow(InvalidArgumentException::class, 'showWhen(Conditions::');
})->with(['>', '<', '>=', '<=', 'has', 'like']);

it('refuses a branch name that is already declared and points to Conditions::in', function () {
    $form = casForm();
    $form->text('a_text');
    $select = $form->select('kind')->options(['a' => 'A', 'b' => 'B']);
    expect(fn () => $select->when('a', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class, 'showWhen(Conditions::in(');
    $select->when('a', fn (Form $f) => $f->text('b_text'));
    expect(fn () => $select->when('b', fn (Form $f) => $f->text('b_text')))->toThrow(InvalidArgumentException::class, 'b_text');
});

it('leaves the form untouched when a branch fails', function () {
    $form = casForm();
    $select = $form->select('kind')->options(['a' => 'A']);
    expect(fn () => $select->when('a', function (Form $f) {
        $f->text('a_text');
        $f->text('kind');
    }))->toThrow(InvalidArgumentException::class);
    expect(array_keys($form->fields()))->toBe(['kind']);
    $select->when('a', fn (Form $f) => $f->text('a_text'));
    expect(array_keys($form->fields()))->toBe(['kind', 'a_text']);
    // An ordinary duplicate outside a branch keeps its usual message.
    expect(fn () => $form->text('a_text'))->toThrow(InvalidArgumentException::class, 'Duplicate or conflicting');
});

it('refuses a non-boolean operand for a switch and a malformed call', function () {
    $form = casForm();
    expect(fn () => $form->switch('flag')->when('yes', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $form->select('kind')->when('in', 'a', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $form->select('kind2')->when('a'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $form->select('kind3')->when('=', 'a', 'nope'))->toThrow(InvalidArgumentException::class);
});

// ---- the server ignores hidden branches -----------------------------------------------------

function casDeclareRoot(Form $f): void
{
    $f->select('kind')->options(['a' => 'A', 'b' => 'B', 'c' => 'C'])
        ->when('a', function (Form $g) {
            $g->text('a_text')->required();
            $g->keyValue('settings', 'Settings')->required();
        })
        ->when('b', function (Form $g) {
            $g->text('b_text')->required();
            $g->list('labels', 'Labels')->required()->min(2);
            $g->tree('picks', 'Picks')->nodes([['id' => 1, 'name' => 'One', 'parent_id' => 0], ['id' => 2, 'name' => 'Two', 'parent_id' => 1]])->required();
        });
}

it('ignores the hidden branch of the root form and saves a branch that becomes visible', function () {
    casResource(casDeclareRoot(...));
    $record = CasRecord::create(['kind' => 'a', 'a_text' => 'A1', 'b_text' => 'B-old', 'settings' => ['k' => 'v'], 'labels' => ['kept'], 'picks' => ['1']]);
    $url = "/admin/cascade/{$record->id}";

    // Hidden drafts are sent whatever they hold; none of them is validated or written.
    $this->putJson($url, ['values' => ['kind' => 'a', 'a_text' => 'A2', 'settings' => [['key' => 'k', 'value' => 'w']], 'b_text' => 'forged', 'labels' => 'forged', 'picks' => ['nope']]])->assertOk();
    expect(casRaw($record->id, 'a_text'))->toBe('A2')
        ->and(casRaw($record->id, 'settings'))->toBe(['k' => 'w'])
        ->and(casRaw($record->id, 'b_text'))->toBe('B-old')
        ->and(casRaw($record->id, 'labels'))->toBe(['kept'])
        ->and(casRaw($record->id, 'picks'))->toBe(['1']);

    // A required field of the hidden branch does not fail; the visible branch's required fields do.
    $this->putJson($url, ['values' => ['kind' => 'b', 'a_text' => '', 'settings' => [], 'b_text' => '', 'labels' => [], 'picks' => []]])
        ->assertUnprocessable()->assertJsonValidationErrors(['b_text', 'labels', 'picks'])->assertJsonMissingValidationErrors(['a_text', 'settings']);
    expect(casRaw($record->id, 'kind'))->toBe('a');

    // Switching makes the branch visible: it validates and saves, and the old branch stays as it was.
    $this->putJson($url, ['values' => ['kind' => 'b', 'a_text' => 'forged', 'settings' => 'forged', 'b_text' => 'B2', 'labels' => ['p', 'q'], 'picks' => ['2']]])->assertOk();
    expect(casRaw($record->id, 'kind'))->toBe('b')
        ->and(casRaw($record->id, 'b_text'))->toBe('B2')
        ->and(casRaw($record->id, 'labels'))->toBe(['p', 'q'])
        ->and(casRaw($record->id, 'picks'))->toBe(['2'])
        ->and(casRaw($record->id, 'a_text'))->toBe('A2')
        ->and(casRaw($record->id, 'settings'))->toBe(['k' => 'w']);
});

it('reports no errors for invalid keyValue, list and tree content in a hidden branch', function () {
    casResource(casDeclareRoot(...));
    $record = CasRecord::create(['kind' => 'c', 'settings' => ['keep' => 'me'], 'labels' => ['kept'], 'picks' => ['1']]);
    $this->putJson("/admin/cascade/{$record->id}", ['values' => [
        'kind' => 'c',
        'settings' => [['key' => 'dup', 'value' => 'x'], ['key' => 'dup', 'value' => 'y'], ['key' => '', 'value' => 'orphan']],
        'labels' => ['one', str_repeat('x', 400)],
        'picks' => ['not-an-id', 99],
        'a_text' => ['array'], 'b_text' => 12,
    ]])->assertOk();
    expect(casRaw($record->id, 'settings'))->toBe(['keep' => 'me'])
        ->and(casRaw($record->id, 'labels'))->toBe(['kept'])
        ->and(casRaw($record->id, 'picks'))->toBe(['1']);
    // The same payload does fail once the branch is the visible one.
    $this->putJson("/admin/cascade/{$record->id}", ['values' => ['kind' => 'a', 'a_text' => 'x', 'settings' => [['key' => 'dup', 'value' => 'x'], ['key' => 'dup', 'value' => 'y']]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['settings.1.key']);
    $this->putJson("/admin/cascade/{$record->id}", ['values' => ['kind' => 'b', 'b_text' => 'x', 'labels' => ['one', str_repeat('x', 400)], 'picks' => ['not-an-id']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['labels.1', 'picks']);
});

it('ignores a hidden branch on create too', function () {
    casResource(casDeclareRoot(...));
    $response = $this->postJson('/admin/cascade', ['values' => ['kind' => 'a', 'a_text' => 'A', 'settings' => [['key' => 'k', 'value' => 'v']], 'b_text' => 'forged', 'labels' => ['x', 'y']]])->assertOk();
    $id = $response->json('id');
    expect(casRaw($id, 'a_text'))->toBe('A')->and(casRaw($id, 'b_text'))->toBeNull()->and(casRaw($id, 'labels'))->toBeNull();
});

it('ignores a hidden switch branch condition the same way', function () {
    casResource(function (Form $f) {
        $f->switch('flag')->when(true, fn (Form $g) => $g->text('a_text')->required());
    });
    $record = CasRecord::create(['flag' => false, 'a_text' => 'old']);
    $this->putJson("/admin/cascade/{$record->id}", ['values' => ['flag' => false, 'a_text' => 'forged']])->assertOk();
    expect(casRaw($record->id, 'a_text'))->toBe('old');
    $this->putJson("/admin/cascade/{$record->id}", ['values' => ['flag' => true, 'a_text' => '']])->assertUnprocessable()->assertJsonValidationErrors(['a_text']);
    $this->putJson("/admin/cascade/{$record->id}", ['values' => ['flag' => true, 'a_text' => 'new']])->assertOk();
    expect(casRaw($record->id, 'a_text'))->toBe('new');
});

function casDeclareRows(Form $f): void
{
    $f->repeater('blocks', 'Blocks', function (Form $row) {
        $row->select('kind')->options(['a' => 'A', 'b' => 'B'])
            ->when('a', function (Form $g) {
                $g->text('a_text')->required();
                $g->keyValue('settings', 'Settings')->required();
            })
            ->when('b', function (Form $g) {
                $g->text('b_text')->required();
                $g->list('labels', 'Labels')->required();
            });
    });
}

it('ignores the hidden branch per JSON row when two rows chose different branches', function () {
    casResource(casDeclareRows(...));
    $record = CasRecord::create(['blocks' => [
        ['_brume' => ['key' => 'r1'], 'kind' => 'a', 'a_text' => 'A1', 'settings' => ['k' => 'v'], 'b_text' => 'B-old', 'labels' => ['kept']],
        ['_brume' => ['key' => 'r2'], 'kind' => 'b', 'b_text' => 'B2', 'labels' => ['l'], 'a_text' => 'A-old', 'settings' => ['o' => 'p']],
    ]]);
    $url = "/admin/cascade/{$record->id}";
    $rows = [
        ['_brume' => ['key' => 'r1'], 'kind' => 'a', 'a_text' => 'A1x', 'settings' => [['key' => 'k', 'value' => 'w']], 'b_text' => '', 'labels' => 'forged'],
        ['_brume' => ['key' => 'r2'], 'kind' => 'b', 'b_text' => 'B2x', 'labels' => ['m'], 'a_text' => '', 'settings' => 'forged'],
    ];
    $this->putJson($url, ['values' => ['blocks' => $rows]])->assertOk();
    $saved = casRaw($record->id, 'blocks');
    expect($saved[0])->toMatchArray(['kind' => 'a', 'a_text' => 'A1x', 'settings' => ['k' => 'w'], 'b_text' => 'B-old', 'labels' => ['kept']])
        ->and($saved[1])->toMatchArray(['kind' => 'b', 'b_text' => 'B2x', 'labels' => ['m'], 'a_text' => 'A-old', 'settings' => ['o' => 'p']]);

    // Each row validates only its own branch.
    // (A failing row ends the check there, as for every field in a repeater, so one row at a time.)
    $bad = $rows;
    $bad[0]['a_text'] = '';
    $this->putJson($url, ['values' => ['blocks' => $bad]])->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks.0.a_text'])
        ->assertJsonMissingValidationErrors(['blocks.0.b_text', 'blocks.0.labels']);
    $bad = $rows;
    $bad[1]['b_text'] = '';
    $this->putJson($url, ['values' => ['blocks' => $bad]])->assertUnprocessable()
        ->assertJsonValidationErrors(['blocks.1.b_text'])
        ->assertJsonMissingValidationErrors(['blocks.1.a_text', 'blocks.1.settings']);

    // Switching a row makes the other branch visible and required.
    $rows = [['_brume' => ['key' => 'r1'], 'kind' => 'b', 'a_text' => 'A1x', 'settings' => [['key' => 'k', 'value' => 'w']], 'b_text' => '', 'labels' => []]];
    $this->putJson($url, ['values' => ['blocks' => $rows]])->assertUnprocessable()->assertJsonValidationErrors(['blocks.0.b_text', 'blocks.0.labels']);
    $rows[0]['b_text'] = 'B3';
    $rows[0]['labels'] = ['z'];
    $this->putJson($url, ['values' => ['blocks' => $rows]])->assertOk();
    expect(casRaw($record->id, 'blocks')[0])->toMatchArray(['kind' => 'b', 'b_text' => 'B3', 'labels' => ['z'], 'a_text' => 'A1x']);
});

it('ignores the hidden branch inside relation rows', function () {
    casResource(function (Form $f) {
        $f->repeater('rows', 'Rows', function (Form $row) {
            $row->select('kind')->options(['a' => 'A', 'b' => 'B'])
                ->when('a', fn (Form $g) => $g->text('a_text')->required())
                ->when('b', fn (Form $g) => $g->text('b_text')->required());
        })->relation('rows');
    });
    $record = CasRecord::create();
    $one = $record->rows()->create(['kind' => 'a', 'a_text' => 'A1', 'b_text' => 'B-old']);
    $two = $record->rows()->create(['kind' => 'b', 'a_text' => 'A-old', 'b_text' => 'B2']);
    $url = "/admin/cascade/{$record->id}";
    $row = fn ($model, array $values) => ['_brume' => ['key' => 'record:'.$model->id, 'id' => (string) $model->id]] + $values;

    $this->putJson($url, ['values' => ['rows' => [
        $row($one, ['kind' => 'a', 'a_text' => 'A1x', 'b_text' => 'forged']),
        $row($two, ['kind' => 'b', 'a_text' => 'forged', 'b_text' => 'B2x']),
    ]]])->assertOk();
    expect($one->fresh()->only(['a_text', 'b_text']))->toBe(['a_text' => 'A1x', 'b_text' => 'B-old'])
        ->and($two->fresh()->only(['a_text', 'b_text']))->toBe(['a_text' => 'A-old', 'b_text' => 'B2x']);

    $this->putJson($url, ['values' => ['rows' => [
        $row($one, ['kind' => 'a', 'a_text' => '', 'b_text' => '']),
        $row($two, ['kind' => 'b', 'a_text' => 'forged', 'b_text' => 'B2x']),
    ]]])->assertUnprocessable()->assertJsonValidationErrors(['rows.0.a_text'])->assertJsonMissingValidationErrors(['rows.0.b_text']);
    $this->putJson($url, ['values' => ['rows' => [
        $row($one, ['kind' => 'a', 'a_text' => 'A1x', 'b_text' => '']),
        $row($two, ['kind' => 'b', 'a_text' => '', 'b_text' => '']),
    ]]])->assertUnprocessable()->assertJsonValidationErrors(['rows.1.b_text'])->assertJsonMissingValidationErrors(['rows.0.b_text', 'rows.1.a_text']);

    $this->putJson($url, ['values' => ['rows' => [
        $row($one, ['kind' => 'b', 'a_text' => 'forged', 'b_text' => 'B1']),
        $row($two, ['kind' => 'b', 'a_text' => 'forged', 'b_text' => 'B2x']),
    ]]])->assertOk();
    expect($one->fresh()->only(['kind', 'a_text', 'b_text']))->toBe(['kind' => 'b', 'a_text' => 'A1x', 'b_text' => 'B1']);
});

// ---- fix round 1 ----------------------------------------------------------------------------

it('refuses a captcha inside a branch', function () {
    $form = casForm();
    $select = $form->select('kind')->options(['a' => 'A']);
    expect(fn () => $select->when('a', fn (Form $f) => $f->captcha()))->toThrow(LogicException::class, 'captcha');
    expect(array_keys($form->fields()))->toBe(['kind']);
});

it('puts the source showWhen in front of every branch condition, whichever is declared first', function (bool $showWhenFirst) {
    $form = casForm();
    $form->switch('flag');
    $source = $form->select('kind')->options(['a' => 'A', 'b' => 'B']);
    $own = Conditions::eq(Conditions::root('flag'), true);
    if ($showWhenFirst) {
        $source->showWhen($own);
    }
    $source->when('a', function (Form $f) {
        $f->text('a_text');
        $f->text('extra');
    });
    if (! $showWhenFirst) {
        $source->showWhen($own);
    }
    $nodes = casNodes($form);
    $gate = casEq('flag', true);
    $both = ['op' => 'all', 'conditions' => [$gate, casEq('kind', 'a')]];
    expect(casShowWhen($nodes)['kind'])->toBe($gate)
        ->and(casShowWhen($nodes)['a_text'])->toBe($both)
        ->and($nodes[2]['showWhen'])->toBe($both);
    casAssertValid($form);
})->with([true, false]);

it('keeps the source showWhen through nested branches and in a row scope', function () {
    $form = casForm();
    $form->switch('flag');
    $form->select('kind')->options(['a' => 'A'])->showWhen(Conditions::eq(Conditions::root('flag'), true))->when('a', function (Form $f) {
        $f->switch('extra')->showWhen(Conditions::eq(Conditions::root('a_text'), 'x'))->when(true, fn (Form $g) => $g->text('b_text'));
    });
    $form->text('a_text');
    $show = casShowWhen(casNodes($form));
    $flag = casEq('flag', true);
    $kind = casEq('kind', 'a');
    $extra = casEq('extra', true);
    expect($show['extra'])->toBe(['op' => 'all', 'conditions' => [$flag, $kind, casEq('a_text', 'x')]])
        ->and($show['b_text'])->toBe(['op' => 'all', 'conditions' => [$flag, $kind, casEq('a_text', 'x'), $extra]]);

    $form = casForm();
    $form->repeater('blocks', 'Blocks', function (Form $row) {
        $row->switch('flag');
        $row->select('kind')->options(['a' => 'A'])->showWhen(Conditions::eq(Conditions::row('flag'), true))->when('a', fn (Form $f) => $f->text('a_text'));
    });
    expect(casShowWhen(casNodes($form)[0]['field']['nodes'])['a_text'])->toBe(['op' => 'all', 'conditions' => [casEq('flag', true, 'row'), casEq('kind', 'a', 'row')]]);
    casAssertValid($form);
});

it('keeps the source showWhen when the declaration is copied', function () {
    $form = casForm();
    $form->switch('flag');
    $source = $form->select('kind')->options(['a' => 'A']);
    $source->when('a', fn (Form $f) => $f->text('a_text'));
    $copy = clone $form;
    $copy->fields()['kind']->showWhen(Conditions::eq(Conditions::root('flag'), true));
    expect(casShowWhen(casNodes($copy))['a_text']['op'])->toBe('all')
        ->and(casShowWhen(casNodes($form))['a_text']['op'])->toBe('eq');
});

function casDeclareGated(Form $f): void
{
    $f->switch('flag');
    $f->select('kind')->options(['a' => 'A', 'b' => 'B'])->when('a', fn (Form $g) => $g->text('a_text')->required());
    $f->fields()['kind']->showWhen(Conditions::eq(Conditions::root('flag'), true));
}

it('keeps a branch inactive while its source is hidden, however stale the source value', function () {
    casResource(casDeclareGated(...));
    $record = CasRecord::create(['flag' => false, 'kind' => 'a', 'a_text' => 'old']);
    $url = "/admin/cascade/{$record->id}";
    $this->putJson($url, ['values' => ['flag' => false, 'kind' => 'a', 'a_text' => 'forged']])->assertOk();
    expect(casRaw($record->id, 'a_text'))->toBe('old')->and(casRaw($record->id, 'kind'))->toBe('a');
    $this->putJson($url, ['values' => ['flag' => false, 'kind' => 'a', 'a_text' => '']])->assertOk();
    // Visible source: the branch behaves as usual.
    $this->putJson($url, ['values' => ['flag' => true, 'kind' => 'a', 'a_text' => '']])->assertUnprocessable()->assertJsonValidationErrors(['a_text']);
    $this->putJson($url, ['values' => ['flag' => true, 'kind' => 'a', 'a_text' => 'new']])->assertOk();
    expect(casRaw($record->id, 'a_text'))->toBe('new');
});

it('keeps a branch inactive while a JSON row source is hidden', function () {
    casResource(function (Form $f) {
        $f->repeater('blocks', 'Blocks', function (Form $row) {
            $row->switch('flag');
            $row->select('kind')->options(['a' => 'A'])->showWhen(Conditions::eq(Conditions::row('flag'), true))->when('a', fn (Form $g) => $g->text('a_text')->required());
        });
    });
    $record = CasRecord::create(['blocks' => [['_brume' => ['key' => 'r1'], 'flag' => false, 'kind' => 'a', 'a_text' => 'old']]]);
    $url = "/admin/cascade/{$record->id}";
    $row = fn (array $v) => ['values' => ['blocks' => [['_brume' => ['key' => 'r1']] + $v]]];
    $this->putJson($url, $row(['flag' => false, 'kind' => 'a', 'a_text' => '']))->assertOk();
    expect(casRaw($record->id, 'blocks')[0]['a_text'])->toBe('old');
    $this->putJson($url, $row(['flag' => true, 'kind' => 'a', 'a_text' => '']))->assertUnprocessable()->assertJsonValidationErrors(['blocks.0.a_text']);
    $this->putJson($url, $row(['flag' => true, 'kind' => 'a', 'a_text' => 'new']))->assertOk();
    expect(casRaw($record->id, 'blocks')[0]['a_text'])->toBe('new');
});

it('keeps a branch inactive while a relation row source is hidden', function () {
    casResource(function (Form $f) {
        $f->repeater('rows', 'Rows', function (Form $row) {
            $row->switch('flag');
            $row->select('kind')->options(['a' => 'A'])->showWhen(Conditions::eq(Conditions::row('flag'), true))->when('a', fn (Form $g) => $g->text('a_text')->required());
        })->relation('rows');
    });
    $record = CasRecord::create();
    $one = $record->rows()->create(['flag' => false, 'kind' => 'a', 'a_text' => 'old']);
    $url = "/admin/cascade/{$record->id}";
    $row = fn (array $v) => ['values' => ['rows' => [['_brume' => ['key' => 'record:'.$one->id, 'id' => (string) $one->id]] + $v]]];
    $this->putJson($url, $row(['flag' => false, 'kind' => 'a', 'a_text' => '']))->assertOk();
    expect($one->fresh()->a_text)->toBe('old');
    $this->putJson($url, $row(['flag' => true, 'kind' => 'a', 'a_text' => '']))->assertUnprocessable()->assertJsonValidationErrors(['rows.0.a_text']);
    $this->putJson($url, $row(['flag' => true, 'kind' => 'a', 'a_text' => 'new']))->assertOk();
    expect($one->fresh()->a_text)->toBe('new');
});

it('does not let a forged source draft open a branch', function (mixed $forged) {
    casResource(casDeclareRoot(...));
    $record = CasRecord::create(['kind' => 'c', 'a_text' => 'old', 'settings' => ['keep' => 'me']]);
    $this->putJson("/admin/cascade/{$record->id}", ['values' => ['kind' => $forged, 'a_text' => 'forged', 'settings' => [['key' => 'x', 'value' => 'y']]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['kind']);
    expect(casRaw($record->id, 'kind'))->toBe('c')
        ->and(casRaw($record->id, 'a_text'))->toBe('old')
        ->and(casRaw($record->id, 'settings'))->toBe(['keep' => 'me']);
})->with(['int zero' => [0], 'array' => [['a']], 'unknown option' => ['zzz']]);

it('checks each operand against the static options of a select or radio', function () {
    $select = casForm()->select('kind')->options(['a' => 'A', 'b' => 'B']);
    expect(fn () => $select->when('x', fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class, '"x"')
        ->and(fn () => $select->when('in', ['a', 'nope'], fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class, '"nope"')
        ->and(fn () => $select->when('notIn', ['q'], fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class, 'kind')
        ->and(fn () => $select->when(null, fn (Form $f) => $f->text('a_text')))->toThrow(InvalidArgumentException::class);
    $select->when('in', ['a', 'b'], fn (Form $f) => $f->text('a_text'));
    // Options declared after when() are checked when the schema is built.
    $form = casForm();
    $form->select('kind')->when('x', fn (Form $f) => $f->text('a_text'))->options(['a' => 'A']);
    expect(fn () => casNodes($form))->toThrow(InvalidArgumentException::class, '"x"');
    $form = casForm();
    $form->radio('kind')->when('a', fn (Form $f) => $f->text('a_text'))->options(['a' => 'A']);
    casAssertValid($form);
    // The HTTP save path checks too.
    $form = casForm();
    $form->select('kind')->when('x', fn (Form $f) => $f->text('a_text'))->options(['a' => 'A']);
    expect(fn () => FormValidator::validate($form, ['kind' => 'a']))->toThrow(InvalidArgumentException::class, '"x"');
});

it('refuses a section or a fieldset in a branch of a table row', function (string $kind) {
    expect(fn () => casForm()->table('t', 'T', fn (Form $row) => $row->select('kind')->options(['a' => 'A'])->when('a', fn (Form $f) => $kind === 'section' ? $f->section('S', fn (Form $g) => $g->text('a_text')) : $f->fieldset('F', fn (Form $g) => $g->text('a_text')))))
        ->toThrow(InvalidArgumentException::class);
})->with(['section', 'fieldset']);

it('compares numeric controls and lists without silently coercing option ids', function () {
    $form = casForm();
    $form->checkbox('roles')->options(['a' => 'A', 'b' => 'B'])
        ->when('containsAll', ['a', 'b'], fn (Form $f) => $f->text('a_text'));
    $condition = Conditions::fromArray(casShowWhen(casNodes($form))['a_text']);
    expect($condition->evaluate(['roles' => ['b', 'a']]))->toBeTrue()
        ->and($condition->evaluate(['roles' => ['a']]))->toBeFalse();
    $price = Conditions::root('price');
    $range = Conditions::all(Conditions::gte($price, 10), Conditions::lt($price, 20));
    $fields = ['price' => ['type' => 'number']];
    foreach (['10' => true, '10.1' => true, '20' => false, 'bad' => true, '' => false] as $n => $expected) {
        expect($range->evaluate(['price' => $n], null, $fields))->toBe($expected);
    }
});

class CasDetail extends CasResource implements HasDetail
{
    use ShowsDetail;

    public function detail(Request $request, Model $record): Page
    {
        return Page::make('Details')->body(Text::make($record->kind));
    }
}

it('resolves a scoped detail page and returns 404 for missing rows', function () {
    casResource(fn (Form $form) => $form->text('kind'));
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])
        ->group(fn () => Route::brumeResource('details', CasDetail::class));
    Route::getRoutes()->refreshNameLookups();
    $id = CasRecord::create(['kind' => 'visible'])->getKey();
    $this->get('/admin/details')->assertOk()->assertSee('show');
    $this->get("/admin/details/{$id}/show")->assertOk()->assertSee('visible');
    $this->get('/admin/details/9999/show')->assertNotFound();
});

it('labels the detail row button in the request locale', function (string $locale, string $label) {
    config(['brume.locale' => $locale]);
    casResource(fn (Form $form) => $form->text('kind'));
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])
        ->group(fn () => Route::brumeResource('details', CasDetail::class));
    Route::getRoutes()->refreshNameLookups();
    CasRecord::create(['kind' => 'visible']);
    $envelope = $this->get('/admin/details')->assertOk()->viewData('page')['props']['envelope'];
    expect(json_encode($envelope, JSON_UNESCAPED_UNICODE))->toContain('"label":"'.$label.'"');
})->with([['en', 'View'], ['zh_TW', '查看'], ['zh_CN', '查看']]);

it('loads dialog options separately while validating against scoped nodes', function () {
    $form = casForm();
    $tree = $form->tree('labels', 'Labels')->nodes([['id' => 1, 'name' => 'One', 'parent_id' => 0]])
        ->remoteTree('/admin/regions')->searchable();
    expect($tree->toSchema()['options'])->toBe([])
        ->and($tree->treeOptions()['options'][0]['value'])->toBe('1')
        ->and($tree->toSchema()['dialog'])->toBeTrue();
});
