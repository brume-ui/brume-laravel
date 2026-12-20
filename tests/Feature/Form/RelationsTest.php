<?php

use Brume\Form\Conditions;
use Brume\Form\DeclarationRegistry;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Form\Relations\RelationPlanner;
use Brume\Form\Relations\RelationSynchronizer;
use Brume\Options\FormOptionContext;
use Brume\Options\OptionContext;
use Brume\Options\OptionSource;
use Brume\Tests\Support\Models\CodeItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GraphRoot extends Model
{
    protected $table = 'graph_roots';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['data' => 'array', 'codes' => 'array'];

    public function children()
    {
        return $this->hasMany(GraphChild::class, 'root_id');
    }

    public function products()
    {
        return $this->hasMany(GraphProduct::class, 'root_id');
    }

    public function gifts()
    {
        return $this->hasMany(GraphGift::class, 'root_id');
    }

    public function owner()
    {
        return $this->belongsTo(GraphProduct::class, 'owner_id');
    }

    public function components()
    {
        return $this->belongsToMany(GraphProduct::class, 'graph_components', 'root_id', 'product_id')->withPivot(['quantity', 'sold']);
    }
}
class GraphChild extends Model
{
    protected $table = 'graph_children';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['data' => 'array'];

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function foreignChildren()
    {
        return $this->hasMany(GraphForeignChild::class, 'parent_id');
    }
}
class GraphForeignChild extends GraphChild
{
    protected $connection = 'other';
}
class GraphProduct extends Model
{
    protected $table = 'graph_products';

    protected $guarded = [];

    public $timestamps = false;

    public function parts()
    {
        return $this->hasMany(GraphChild::class, 'product_id');
    }
}
class GraphGift extends Model
{
    use SoftDeletes;

    protected $table = 'graph_gifts';

    protected $guarded = [];

    public $timestamps = false;
}

function graphForm(): Form
{
    return Form::make(GraphRoot::class)->urls(fn ($r) => ['edit' => '/roots/'.$r->id]);
}
function graphSource(): OptionSource
{
    return OptionSource::make(fn () => GraphProduct::where('tenant', 1)->where('active', true))->label('name');
}
function graphSave(Form $form, ?Model $root, array $values): array
{
    return (new FormSaver)->save($form, $root, Request::create('/', 'PUT', ['values' => $values]));
}
function graphRow(Model $row, array $values = []): array
{
    return ['_brume' => ['key' => 'record:'.$row->id, 'id' => (string) $row->id]] + $values;
}
function graphTree(Form $form, int $depth): void
{
    $form->text('name')->required();
    if ($depth > 0) {
        $form->repeater('children', 'Children', fn ($row) => graphTree($row, $depth - 1))->relation('children')->orderColumn('position');
    }
}

it('belongsTo assigns clears and rejects scoped foreign ids', function () {
    $root = GraphRoot::create();
    $owned = GraphProduct::create();
    $foreign = GraphProduct::create(['tenant' => 2]);
    $form = graphForm();
    $form->relationPicker('owner', 'Owner', graphSource())->relation('owner')->multiple(false);
    graphSave($form, $root, ['owner' => ['id' => (string) $owned->id]]);
    expect($root->fresh()->owner_id)->toBe($owned->id);
    expect($form->fields()['owner']->valueFor($root->fresh()))->toBe(['id' => (string) $owned->id]);
    expect(fn () => graphSave($form, $root, ['owner' => ['id' => (string) $foreign->id]]))->toThrow(ValidationException::class);
    expect($root->fresh()->owner_id)->toBe($owned->id);
    graphSave($form, $root, ['owner' => null]);
    expect($root->fresh()->owner_id)->toBeNull();
});

it('direct hasMany reassigns and nulls removed products', function () {
    $root = GraphRoot::create();
    $other = GraphRoot::create();
    $old = GraphProduct::create(['root_id' => $root->id]);
    $new = GraphProduct::create(['root_id' => $other->id]);
    $form = graphForm();
    $form->relationPicker('products', 'Products', graphSource())->relation('products');
    graphSave($form, $root, ['products' => [['id' => (string) $new->id]]]);
    expect($new->fresh()->root_id)->toBe($root->id)->and($old->fresh()->root_id)->toBeNull();
    graphSave($form, $root, []);
    expect($new->fresh()->root_id)->toBe($root->id);
    graphSave($form, $root, ['products' => []]);
    expect($new->fresh()->root_id)->toBeNull();
});

it('belongsToMany preserves selected pivot quantities and counters', function () {
    $root = GraphRoot::create();
    $one = GraphProduct::create();
    $two = GraphProduct::create();
    $root->components()->attach($one, ['quantity' => 3, 'sold' => 9]);
    $seen = [];
    $form = graphForm();
    $field = $form->relationPicker('components', 'Components', graphSource())->relation('components')->extra(function ($row) use (&$seen) {
        $row->number('quantity')->required()->readOnly(function ($record) use (&$seen) {
            $seen[] = $record;

            return false;
        });
    });
    expect($field->valueFor($root)[0]['quantity'])->toBe(3);
    graphSave($form, $root, ['components' => [['id' => (string) $one->id, 'quantity' => 7], ['id' => (string) $two->id, 'quantity' => 2]]]);
    expect($root->components()->find($one->id)->pivot->quantity)->toBe(7)->and($root->components()->find($one->id)->pivot->sold)->toBe(9)
        ->and($root->components()->find($two->id)->pivot->quantity)->toBe(2);
    expect(collect($seen)->filter()->every(fn ($record) => $record instanceof Pivot))->toBeTrue();
    expect(in_array(null, $seen, true))->toBeTrue();
});

it('intermediary restore preserves identity and counters', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $gift = GraphGift::create(['root_id' => $root->id, 'product_id' => $product->id, 'sold' => 17]);
    $form = graphForm();
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->restoreRemoved()->extra(fn ($row) => $row->number('quantity')->required());
    graphSave($form, $root, ['gifts' => []]);
    expect($gift->fresh()->trashed())->toBeTrue();
    graphSave($form, $root, ['gifts' => [['id' => (string) $product->id, 'quantity' => 4, 'sold' => 0]]]);
    expect($gift->fresh()->trashed())->toBeFalse()->and($gift->fresh()->sold)->toBe(17)->and($gift->fresh()->quantity)->toBe(4)->and(GraphGift::withTrashed()->count())->toBe(1);
});

it('ambiguous historical association rejects atomically', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    foreach ([1, 2] as $unused) {
        $gift = GraphGift::create(['root_id' => $root->id, 'product_id' => $product->id]);
        $gift->delete();
    }
    $form = graphForm();
    $form->text('name');
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->restoreRemoved();
    expect(fn () => graphSave($form, $root, ['name' => 'changed', 'gifts' => [['id' => (string) $product->id]]]))->toThrow(ValidationException::class);
    expect($root->fresh()->name)->toBe('root')->and(GraphGift::count())->toBe(0);
});

it('four level repeater updates in place and orders on create and edit', function () {
    $form = graphForm();
    graphTree($form, 4);
    $leaf = ['_brume' => ['key' => 'leaf'], 'name' => 'four'];
    $values = $leaf;
    for ($n = 3; $n >= 1; $n--) {
        $values = ['_brume' => ['key' => 'level'.$n], 'name' => 'level'.$n, 'children' => [$values]];
    }
    $response = graphSave($form, null, ['name' => 'created', 'children' => [$values]]);
    $root = GraphRoot::findOrFail($response['id']);
    $one = $root->children()->first();
    $two = $one->children()->first();
    $three = $two->children()->first();
    $four = $three->children()->first();
    $four->update(['sold' => 19]);
    $sibling = $three->children()->create(['name' => 'sibling', 'position' => 1]);
    $edited = graphRow($three, ['name' => 'three', 'children' => [graphRow($sibling, ['name' => 'first']), graphRow($four, ['name' => 'last'])]]);
    $edited = graphRow($two, ['name' => 'two', 'children' => [$edited]]);
    $edited = graphRow($one, ['name' => 'one', 'children' => [$edited]]);
    graphSave($form, $root, ['name' => 'edited', 'children' => [$edited]]);
    expect(GraphChild::count())->toBe(5)->and($four->fresh()->sold)->toBe(19)->and($four->fresh()->name)->toBe('last')->and($four->fresh()->position)->toBe(1)->and($sibling->fresh()->position)->toBe(0);
});

it('foreign final child leaves siblings unchanged before any mutation', function () {
    $root = GraphRoot::create();
    $one = $root->children()->create();
    $other = GraphRoot::create()->children()->create();
    $writes = [];
    GraphChild::saving(function ($model) use (&$writes) {
        $writes[] = $model->id;
    });
    $form = graphForm();
    $form->text('name');
    $form->repeater('children', 'Children', fn ($r) => $r->text('name'))->relation('children');
    expect(fn () => graphSave($form, $root, ['name' => 'bad', 'children' => [graphRow($one, ['name' => 'first']), graphRow($other, ['name' => 'foreign'])]]))->toThrow(ValidationException::class);
    expect($root->fresh()->name)->toBe('root')->and($one->fresh()->name)->toBe('child')->and($writes)->toBe([]);
    GraphChild::flushEventListeners();
});

it('duplicate keys ids and numeric aliases reject before mutation', function ($kind) {
    $root = GraphRoot::create();
    $one = $root->children()->create();
    $form = graphForm();
    $form->repeater('children', 'Children', fn ($r) => $r->text('name'))->relation('children');
    $a = graphRow($one, ['name' => 'bad']);
    $b = graphRow($one);
    if ($kind === 'id') {
        $b['_brume']['key'] = 'other';
    }
    if ($kind === 'alias') {
        $a['_brume']['id'] = '0'.$one->id;
        $b = ['_brume' => ['key' => 'new']];
    }
    expect(fn () => graphSave($form, $root, ['children' => [$a, $b]]))->toThrow(ValidationException::class);
    expect($one->fresh()->name)->toBe('child');
})->with(['key', 'id', 'alias']);

it('nested failure rolls back all rows', function () {
    $root = GraphRoot::create();
    $one = $root->children()->create();
    $two = $one->children()->create();
    $form = graphForm();
    graphTree($form, 2);
    GraphChild::saved(function ($row) use ($two) {
        if ($row->id === $two->id) {
            throw new RuntimeException('nested failure');
        }
    });
    expect(fn () => graphSave($form, $root, ['name' => 'changed', 'children' => [graphRow($one, ['name' => 'changed', 'children' => [graphRow($two, ['name' => 'changed'])]])]]))->toThrow(RuntimeException::class, 'nested failure');
    expect($root->fresh()->name)->toBe('root')->and($one->fresh()->name)->toBe('child')->and($two->fresh()->name)->toBe('child');
    GraphChild::flushEventListeners();
});

it('locks and refreshes root before editing callbacks validation and saving hook', function () {
    $stale = GraphRoot::create(['sold' => 1]);
    $stale->newQuery()->whereKey($stale->id)->update(['sold' => 12]);
    $form = graphForm();
    $form->number('sold')->readOnly();
    $form->text('name')->required()->showWhen(Conditions::eq(Conditions::root('sold'), 12));
    $form->editing(function ($record, $f) {
        if ($record->sold === 12) {
            $f->text('code')->required();
        }
    });
    expect(fn () => graphSave($form, $stale, ['sold' => 1]))->toThrow(ValidationException::class);
    $form->saving(function ($record, &$values) {
        expect($record->sold)->toBe(12);
        $record->sold = 13;
        $values['code'] = 'hook';
    });
    graphSave($form, $stale, ['name' => 'valid', 'code' => 'ok']);
    expect($stale->fresh()->sold)->toBe(13)->and($stale->fresh()->code)->toBe('hook')->and($stale->fresh()->name)->toBe('root');
});

it('rejects mixed connections before any write', function () {
    config(['database.connections.other' => config('database.connections.sqlite')]);
    $root = GraphRoot::create();
    $child = $root->children()->create();
    $form = graphForm();
    $form->text('name');
    $form->repeater('children', 'Children', function ($row) {
        $row->repeater('foreignChildren', 'Foreign', fn ($leaf) => $leaf->text('name'))->relation('foreignChildren');
    })->relation('children');
    expect(fn () => graphSave($form, $root, ['name' => 'bad', 'children' => [graphRow($child, ['foreignChildren' => []])]]))->toThrow(ValidationException::class);
    expect($root->fresh()->name)->toBe('root');
});

it('validates actual hook adjusted graph before any sibling write', function () {
    $root = GraphRoot::create();
    $child = $root->children()->create();
    $foreign = GraphRoot::create()->children()->create();
    $writes = [];
    $form = graphForm();
    $form->repeater('children', 'Children', fn ($row) => $row->text('name'))->relation('children');
    $form->saving(function ($record, &$values) use ($foreign) {
        $values['children'][] = graphRow($foreign, ['name' => 'hook foreign']);
    });
    GraphChild::saving(function ($row) use (&$writes) {
        $writes[] = $row->id;
    });
    expect(fn () => graphSave($form, $root, ['children' => [graphRow($child, ['name' => 'first'])]]))->toThrow(ValidationException::class);
    expect($writes)->toBe([])->and($child->fresh()->name)->toBe('child');
    GraphChild::flushEventListeners();
});

it('validates remote scalar and multiple choices with authoritative dependencies and preserves tags freedom', function () {
    $root = GraphRoot::create(['sold' => 1]);
    $allowed = GraphProduct::create();
    $foreign = GraphProduct::create(['tenant' => 2]);
    $source = OptionSource::make(fn ($context) => GraphProduct::where('tenant', $context->dependencies['tenant']))->label('name');
    $form = graphForm();
    $form->number('sold')->readOnly();
    $form->select('code')->remote($source, ['tenant' => Conditions::root('sold')]);
    $form->multipleSelect('codes')->remote($source, ['tenant' => Conditions::root('sold')]);
    expect(fn () => graphSave($form, $root, ['sold' => 2, 'code' => (string) $foreign->id]))->toThrow(ValidationException::class);
    expect(fn () => graphSave($form, $root, ['codes' => [(string) $allowed->id, (string) $foreign->id]]))->toThrow(ValidationException::class);
    graphSave($form, $root, ['code' => (string) $allowed->id, 'codes' => [(string) $allowed->id]]);
    expect($root->fresh()->code)->toBe((string) $allowed->id)->and($root->fresh()->codes)->toBe([(string) $allowed->id]);
    $free = graphForm();
    $free->tags('codes')->remote(graphSource());
    graphSave($free, $root, ['codes' => ['free text']]);
    expect($root->fresh()->codes)->toBe(['free text']);
});

it('rejects unchanged explicitly submitted ineligible selections but preserves omitted readonly and removed selections', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create(['root_id' => $root->id]);
    $product->update(['active' => false]);
    $form = graphForm();
    $form->text('name');
    $field = $form->relationPicker('products', 'Products', graphSource())->relation('products');
    expect(fn () => graphSave($form, $root, ['name' => 'bad', 'products' => [['id' => (string) $product->id]]]))->toThrow(ValidationException::class);
    expect($root->fresh()->name)->toBe('root');
    graphSave($form, $root, ['name' => 'omitted']);
    expect($product->fresh()->root_id)->toBe($root->id);
    $field->readOnly();
    graphSave($form, $root, ['products' => [['id' => '9999']]]);
    expect($product->fresh()->root_id)->toBe($root->id);
    $fresh = graphForm();
    $fresh->relationPicker('products', 'Products', graphSource())->relation('products');
    graphSave($fresh, $root, ['products' => []]);
    expect($product->fresh()->root_id)->toBeNull();
});

it('uses relation child authority before root numeric conditions and exact money comparison', function () {
    $root = GraphRoot::create();
    $child = $root->children()->create(['sold' => 500]);
    $form = graphForm();
    $form->text('name')->required()->showWhen(Conditions::eq(Conditions::root('children.0.sold'), '500.00'));
    $form->repeater('children', 'Children', function ($row) {
        $row->decimal('sold')->decimals(2)->readOnly();
        $row->text('name');
    })->relation('children');
    expect(fn () => graphSave($form, $root, ['children' => [graphRow($child, ['sold' => '0', 'name' => 'changed'])]]))->toThrow(ValidationException::class);
    graphSave($form, $root, ['name' => 'required', 'children' => [graphRow($child, ['sold' => '0', 'name' => 'changed'])]]);
    expect($root->fresh()->name)->toBe('required')->and($child->fresh()->sold)->toBe(500);
});

it('keeps JSON callback global nullable root below relation rows and strips HTTP unknowns', function ($create) {
    $root = $create ? null : GraphRoot::create(['sold' => 7]);
    $child = $root?->children()->create(['sold' => 21]);
    $seen = [];
    $form = graphForm();
    $form->repeater('children', 'Children', function ($row) use (&$seen) {
        $row->text('name');
        $row->repeater('data', 'JSON', function ($json) use (&$seen) {
            $json->text('name')->readOnly(function ($context) use (&$seen) {
                $seen[] = $context;

                return false;
            });
            $json->component('opaque', 'Opaque', 'Json');
        });
    })->relation('children');
    $row = ['_brume' => ['key' => 'new'], 'name' => 'child', 'data' => [['_brume' => ['key' => 'json'], 'name' => 'ok', 'opaque' => (object) [], 'forged' => true]]];
    if ($child) {
        $row['_brume'] = graphRow($child)['_brume'];
    }
    $request = Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['values' => ['children' => [$row]]]));
    $response = (new FormSaver)->save($form, $root, $request);
    $saved = GraphRoot::findOrFail($response['id'])->children()->first();
    $data = json_decode($saved->getRawOriginal('data'));
    expect($data[0]->opaque)->toBeInstanceOf(stdClass::class)->and(isset($data[0]->forged))->toBeFalse();
    expect(collect($seen)->every(fn ($context) => $create ? $context === null : $context instanceof GraphRoot && $context->sold === 7))->toBeTrue();
})->with([false, true]);

it('resolves root numeric source dependencies after relation reorder with locked row authority', function () {
    $root = GraphRoot::create();
    $one = $root->children()->create(['sold' => 1]);
    $two = $root->children()->create(['sold' => 2]);
    $allowed = GraphProduct::create(['tenant' => 2]);
    $wrong = GraphProduct::create(['tenant' => 1]);
    $form = graphForm();
    $form->select('code')->remote(OptionSource::make(fn ($c) => GraphProduct::where('tenant', $c->dependencies['tenant']))->label('name'), ['tenant' => Conditions::root('children.0.sold')]);
    $form->repeater('children', 'Children', fn ($row) => $row->number('sold')->readOnly())->relation('children');
    $rows = [graphRow($two, ['sold' => 1]), graphRow($one, ['sold' => 2])];
    expect(fn () => graphSave($form, $root, ['code' => (string) $wrong->id, 'children' => $rows]))->toThrow(ValidationException::class);
    graphSave($form, $root, ['code' => (string) $allowed->id, 'children' => $rows]);
    expect($root->fresh()->code)->toBe((string) $allowed->id);
});

it('rejects picker aliases before extra callbacks use new row authority', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $gift = $root->gifts()->create(['product_id' => $product->id, 'sold' => 6]);
    $contexts = [];
    $form = graphForm();
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->extra(function ($row) use (&$contexts) {
        $row->number('quantity')->readOnly(function ($record) use (&$contexts) {
            $contexts[] = $record;

            return $record?->sold > 0;
        });
    });
    expect(fn () => graphSave($form, $root, ['gifts' => [['id' => '0'.$product->id, 'quantity' => 88]]]))->toThrow(ValidationException::class);
    expect($contexts)->toBe([])->and($gift->fresh()->quantity)->toBe(1);
});

it('rejects pivot association metadata declarations', function () {
    $root = GraphRoot::create();
    $form = graphForm();
    $field = $form->relationPicker('components', 'Components', graphSource())->relation('components')->extra(fn ($row) => $row->number('root_id'));
    expect(fn () => $field->relationship($root))->toThrow(InvalidArgumentException::class);
});

it('ignores inactive relation input including foreign identities', function () {
    $root = GraphRoot::create(['sold' => 0]);
    $child = $root->children()->create();
    $foreign = GraphRoot::create()->children()->create();
    $form = graphForm();
    $form->number('sold')->readOnly();
    $form->repeater('children', 'Children', fn ($row) => $row->text('name'))->relation('children')->enableWhen(Conditions::eq(Conditions::root('sold'), 1));
    graphSave($form, $root, ['children' => [graphRow($foreign, ['name' => 'forged'])]]);
    expect($child->fresh()->root_id)->toBe($root->id)->and($foreign->fresh()->name)->toBe('child');
});

it('writes belongsTo extras to scoped selection retaining undeclared attributes and correct callbacks', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create(['name' => 'old', 'tenant' => 1]);
    $seen = [];
    $form = graphForm();
    $form->relationPicker('owner', 'Owner', graphSource())->relation('owner')->multiple(false)->extra(function ($row) use (&$seen) {
        $row->text('name')->readOnly(function ($model) use (&$seen) {
            $seen[] = $model?->id;

            return false;
        });
    });
    graphSave($form, $root, ['owner' => ['id' => (string) $product->id, 'name' => 'new association']]);
    expect($product->fresh()->name)->toBe('new association')->and($product->fresh()->tenant)->toBe(1)->and(array_unique($seen))->toBe([null]);
    $seen = [];
    graphSave($form, $root, ['owner' => ['id' => (string) $product->id, 'name' => 'existing']]);
    expect($product->fresh()->name)->toBe('existing')->and(array_unique($seen))->toBe([$product->id]);
});

it('does not update belongsTo extras before a later invalid sibling', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $foreign = GraphRoot::create()->children()->create();
    $form = graphForm();
    $form->relationPicker('owner', 'Owner', graphSource())->relation('owner')->multiple(false)->extra(fn ($row) => $row->text('name'));
    $form->repeater('children', 'Children', fn ($row) => $row->text('name'))->relation('children');
    expect(fn () => graphSave($form, $root, ['owner' => ['id' => (string) $product->id, 'name' => 'bad'], 'children' => [graphRow($foreign)]]))->toThrow(ValidationException::class);
    expect($product->fresh()->name)->toBe('product')->and($root->fresh()->owner_id)->toBeNull();
});

it('rejects unclaimable nested upload replacement until graph archival is installed', function () {
    $root = GraphRoot::create();
    $child = $root->children()->create(['name' => 'files/old.png']);
    $form = graphForm()->id('nested-upload');
    $form->repeater('children', 'Children', fn ($row) => $row->file('name'))->relation('children');
    expect(fn () => graphSave($form, $root, ['children' => [graphRow($child, ['name' => ['token' => 'unarchived']])]]))->toThrow(ValidationException::class);
    expect($child->fresh()->name)->toBe('files/old.png');
    graphSave($form, $root, ['children' => [graphRow($child, ['name' => ['path' => 'files/old.png']])]]);
    expect($child->fresh()->name)->toBe('files/old.png');
});

it('keeps a frozen plan despite caller mutations and exposes prehook raw removal inventory', function () {
    $root = GraphRoot::create(['name' => 'old']);
    $child = $root->children()->create(['name' => 'files/old.png']);
    $form = graphForm()->id('nested-upload');
    $form->text('name');
    $form->repeater('children', 'Children', fn ($row) => $row->file('name'))->relation('children');
    $root->getConnection()->transaction(function () use ($form, $root, $child) {
        $plan = (new RelationPlanner)->plan($form, $root, ['name' => 'planned', 'children' => []], $root);
        $operations = $plan->operations();
        $operations['model']->name = 'tampered';
        $operations['fields']['name']->readOnly();
        $original = $plan->inventory()['original'];
        expect(collect($original)->contains(fn ($field) => $field['owner']?->is($child) && $field['stored'] === 'files/old.png'))->toBeTrue();
        (new RelationSynchronizer)->save($plan);
        expect($root->fresh()->name)->toBe('planned')->and(GraphChild::find($child->id))->toBeNull();
    });
});

it('uses pivot quantities and null new pivot context for option dependencies', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $new = GraphProduct::create();
    $root->components()->attach($product, ['quantity' => 8]);
    $form = graphForm()->forRecord($root);
    $form->select('code')->remote(graphSource(), ['quantity' => Conditions::root('components.0.quantity')]);
    $form->relationPicker('components', 'Components', graphSource())->relation('components')->extra(fn ($row) => $row->number('quantity')->readOnly(fn ($record) => $record !== null));
    $registry = new DeclarationRegistry($form->fields(), $root);
    foreach ([[$product, 8], [$new, 999]] as [$selected, $expected]) {
        $resolver = new FormOptionContext($form, $registry, []);
        $context = $resolver->resolve($registry->entries['code'], [], (object) ['quantity' => 999], (object) ['quantity' => [(object) ['path' => 'components', 'key' => (string) $selected->id, 'id' => (string) $selected->id]]]);
        expect($context->dependencies['quantity'])->toBe($expected);
    }
});

it('does not run source query with unvalidated whole collection children', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $invoked = 0;
    $form = graphForm();
    $form->select('code')->remote(OptionSource::make(function ($context) use (&$invoked) {
        $invoked++;

        return GraphProduct::query();
    })->label('name'), ['data' => Conditions::root('data')]);
    $form->repeater('data', 'Data', fn ($row) => $row->component('opaque', 'Opaque', 'Json')->childRules(['needed' => ['required', 'string']]));
    expect(fn () => graphSave($form, $root, ['code' => (string) $product->id, 'data' => [['_brume' => ['key' => 'one'], 'opaque' => (object) ['needed' => []]]]]))->toThrow(ValidationException::class);
    expect($invoked)->toBe(0);
});

it('applies selection exclusions by source identity even when extra values differ', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $form = graphForm();
    $form->relationPicker('products', 'Products', graphSource())->relation('products')->extra(fn ($row) => $row->text('name'))->excludeSelectedIn([Conditions::root('components')]);
    $form->relationPicker('components', 'Components', graphSource())->relation('components')->extra(fn ($row) => $row->number('quantity'));
    expect(fn () => graphSave($form, $root, ['products' => [['id' => (string) $product->id, 'name' => 'other']], 'components' => [['id' => (string) $product->id, 'quantity' => 5]]]))->toThrow(ValidationException::class);
    expect($product->fresh()->root_id)->toBeNull()->and($root->components()->count())->toBe(0);
});

it('rejects relation identity aliases mapped through editable fields', function () {
    $root = GraphRoot::create();
    $child = $root->children()->create();
    $other = GraphRoot::create();
    $form = graphForm();
    $form->repeater('children', 'Children', fn ($row) => $row->number('owner')->attribute('root_id'))->relation('children');
    expect(fn () => graphSave($form, $root, ['children' => [graphRow($child, ['owner' => $other->id])]]))->toThrow(InvalidArgumentException::class);
    expect($child->fresh()->root_id)->toBe($root->id);
});

it('reinitializes stale cached declarations against protected counters', function () {
    $root = GraphRoot::create(['sold' => 0]);
    $form = graphForm()->forRecord($root);
    $form->editing(function ($record, $form) {
        if ($record->sold === 0) {
            $form->text('name');
        } else {
            $form->text('code')->required();
        }
    });
    $form->initialize();
    GraphRoot::whereKey($root->id)->update(['sold' => 9]);
    expect(fn () => graphSave($form, $root, ['name' => 'forged']))->toThrow(ValidationException::class);
    graphSave($form, $root, ['name' => 'forged', 'code' => 'valid']);
    expect($root->fresh()->name)->toBe('root')->and($root->fresh()->sold)->toBe(9)->and(array_keys($form->fields()))->toBe(['code']);
});

it('canonicalizes ancestor source identities before nested container callbacks', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $root->gifts()->create(['product_id' => $product->id]);
    $seen = [];
    $form = graphForm();
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->extra(function ($row) use (&$seen) {
        $row->repeater('data', 'Data', fn ($json) => $json->text('name'))->readOnly(function ($context) use (&$seen) {
            $seen[] = $context;

            return false;
        });
    });
    expect(fn () => graphSave($form, $root, ['gifts' => [['id' => '0'.$product->id, 'data' => []]]]))->toThrow(ValidationException::class);
    expect($seen)->toBe([]);
});

it('validates new ancestor eligibility before invoking a nested dependent source', function () {
    $root = GraphRoot::create();
    $foreign = GraphProduct::create(['tenant' => 2]);
    $called = 0;
    $form = graphForm();
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->extra(function ($row) use (&$called) {
        $row->select('quantity')->remote(OptionSource::make(function () use (&$called) {
            $called++;

            return GraphProduct::query();
        })->label('name'));
    });
    expect(fn () => graphSave($form, $root, ['gifts' => [['id' => (string) $foreign->id, 'quantity' => (string) $foreign->id]]]))->toThrow(ValidationException::class);
    expect($called)->toBe(0);
});

it('validates custom children of whole collection dependencies before ancestor source callbacks', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $called = 0;
    $form = graphForm();
    $form->relationPicker('gifts', 'Gifts', OptionSource::make(function () use (&$called) {
        $called++;

        return GraphProduct::query();
    })->label('name'))->relation('gifts')->associateBy('product_id')->remote(OptionSource::make(function () use (&$called) {
        $called++;

        return GraphProduct::query();
    })->label('name'), ['data' => Conditions::root('data')])->extra(fn ($row) => $row->number('quantity'));
    $form->repeater('data', 'Data', fn ($row) => $row->component('opaque', 'Opaque', 'Json')->childRules(['needed' => ['required', 'string']]));
    expect(fn () => graphSave($form, $root, ['gifts' => [['id' => (string) $product->id, 'quantity' => 1]], 'data' => [['_brume' => ['key' => 'x'], 'opaque' => (object) ['needed' => []]]]]))->toThrow(ValidationException::class);
    expect($called)->toBe(0);
});

it('ignores inactive picker aliases and duplicate row metadata', function () {
    $root = GraphRoot::create(['sold' => 0]);
    $product = GraphProduct::create();
    $form = graphForm();
    $form->number('sold')->readOnly();
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->enableWhen(Conditions::eq(Conditions::root('sold'), 1))->extra(fn ($row) => $row->number('quantity'));
    graphSave($form, $root, ['gifts' => [['id' => '0'.$product->id, 'quantity' => 1], ['id' => '0'.$product->id, 'quantity' => 2]]]);
    expect($root->gifts()->count())->toBe(0);
});

it('rejects model relations under JSON storage owners at declaration resolution', function () {
    $root = GraphRoot::create();
    $child = $root->children()->create();
    $form = graphForm();
    $form->repeater('data', 'JSON', fn ($row) => $row->repeater('children', 'Children', fn ($child) => $child->text('name'))->relation('children'));
    expect(fn () => graphSave($form, $root, ['data' => [['_brume' => ['key' => 'json'], 'children' => [graphRow($child, ['name' => 'bad'])]]]]))->toThrow(InvalidArgumentException::class);
    expect($child->fresh()->name)->toBe('child');
});

it('verifies zero extra whole picker dependencies before querying dependents', function () {
    $root = GraphRoot::create();
    $foreign = GraphProduct::create(['tenant' => 2]);
    $called = 0;
    $form = graphForm();
    $form->relationPicker('components', 'Components', graphSource())->relation('components');
    $form->relationPicker('gifts', 'Gifts', OptionSource::make(function () use (&$called) {
        $called++;

        return GraphProduct::query();
    })->label('name'))->relation('gifts')->associateBy('product_id')->remote(OptionSource::make(function () use (&$called) {
        $called++;

        return GraphProduct::query();
    })->label('name'), ['components' => Conditions::root('components')])->extra(fn ($row) => $row->number('quantity'));
    expect(fn () => graphSave($form, $root, ['components' => [['id' => (string) $foreign->id]], 'gifts' => [['id' => (string) $foreign->id, 'quantity' => 2]]]))->toThrow(ValidationException::class);
    expect($called)->toBe(0);
});

it('preserves exact string selection identities including numeric looking and case sensitive keys', function () {
    foreach (['02', '2', 'abc'] as $id) {
        CodeItem::create(['code' => $id, 'name' => $id]);
    }
    $root = GraphRoot::create();
    $form = graphForm();
    $source = OptionSource::make(CodeItem::class)->label('name');
    $form->select('code')->remote($source);
    $form->multipleSelect('codes')->remote($source);
    graphSave($form, $root, ['code' => '02', 'codes' => ['02', '2']]);
    expect($root->fresh()->code)->toBe('02')->and($root->fresh()->codes)->toBe(['02', '2']);
    expect(fn () => graphSave($form, $root, ['code' => 'ABC']))->toThrow(ValidationException::class);
    expect($root->fresh()->code)->toBe('02');
});

it('rejects actual recursive source projection cycles before graph writes', function () {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $form = graphForm();
    $form->relationPicker('components', 'Components', graphSource())->relation('components')->remote(graphSource(), ['gifts' => Conditions::root('gifts')]);
    $form->relationPicker('gifts', 'Gifts', graphSource())->relation('gifts')->associateBy('product_id')->remote(graphSource(), ['components' => Conditions::root('components')]);
    expect(fn () => graphSave($form, $root, ['components' => [['id' => (string) $product->id]], 'gifts' => [['id' => (string) $product->id]]]))->toThrow(ValidationException::class);
    expect($root->components()->count())->toBe(0)->and($root->gifts()->count())->toBe(0);
});

it('allows shared acyclic whole collection projections with readonly values and semantic custom objects', function () {
    $root = GraphRoot::create(['data' => [['_brume' => ['key' => 'json'], 'amount' => '500.00', 'opaque' => (object) [], 'undeclared' => 'not projected']]]);
    $product = GraphProduct::create();
    $contexts = [];
    $source = OptionSource::make(function ($context) use (&$contexts) {
        $contexts[] = $context->dependencies['data'];

        return GraphProduct::query();
    })->label('name');
    $form = graphForm();
    $form->select('code')->remote($source, ['data' => Conditions::root('data')]);
    $form->multipleSelect('codes')->remote($source, ['data' => Conditions::root('data')]);
    $form->repeater('data', 'Data', function ($row) {
        $row->decimal('amount')->decimals(2)->readOnly();
        $row->component('opaque', 'Opaque', 'Json');
    });
    graphSave($form, $root, ['code' => (string) $product->id, 'codes' => [(string) $product->id], 'data' => [['_brume' => ['key' => 'json'], 'amount' => '0', 'opaque' => (object) [], 'forged' => true]]]);
    foreach ($contexts as $data) {
        expect($data[0]['amount'])->toBe('500.00')->and($data[0]['opaque'])->toBeInstanceOf(stdClass::class)->and(array_keys($data[0]))->toBe(['_brume', 'amount', 'opaque']);
    }
});

it('keeps explicit remote choice validation rules in addition to source eligibility', function () {
    $root = GraphRoot::create();
    $one = GraphProduct::create();
    $two = GraphProduct::create();
    $form = graphForm();
    $form->select('code')->remote(graphSource())->rules([Rule::in([(string) $one->id])]);
    expect(fn () => graphSave($form, $root, ['code' => (string) $two->id]))->toThrow(ValidationException::class);
    expect($root->fresh()->code)->toBeNull();
});

class GraphAlternateKeyRoot extends GraphRoot
{
    public function components()
    {
        return $this->belongsToMany(GraphProduct::class, 'graph_alternate_components', 'root_id', 'product_code', 'id', 'name')->withPivot(['quantity', 'sold']);
    }
}

it('round one persists alternate pivot keys independently from source primary identities', function () {
    $root = GraphAlternateKeyRoot::create();
    $product = GraphProduct::create(['name' => 'SKU-A']);
    $form = Form::make(GraphAlternateKeyRoot::class)->urls(fn ($r) => ['edit' => '/roots/'.$r->id]);
    $field = $form->relationPicker('components', 'Components', graphSource())->relation('components')->extra(fn ($row) => $row->number('quantity'));
    graphSave($form, $root, ['components' => [['id' => (string) $product->id, 'quantity' => 3]]]);
    expect($root->components()->first()?->id)->toBe($product->id)->and($field->valueFor($root))->toBe([['id' => (string) $product->id, 'quantity' => 3]]);
    $root->components()->updateExistingPivot('SKU-A', ['sold' => 17]);
    graphSave($form, $root, ['components' => [['id' => (string) $product->id, 'quantity' => 9]]]);
    expect($root->components()->first()->pivot->quantity)->toBe(9)->and($root->components()->first()->pivot->sold)->toBe(17);
    graphSave($form, $root, ['components' => []]);
    expect($root->getConnection()->table('graph_alternate_components')->count())->toBe(0);
});

function graphNewOwnerForm(string $mode, array &$contexts): Form
{
    $form = graphForm();
    $form->relationPicker($mode, 'Selected owner', graphSource())->relation($mode)->multiple($mode === 'products')->extra(function ($row) use (&$contexts) {
        $row->text('name')->readOnly(function ($record) use (&$contexts) {
            $contexts['owner'][] = $record;

            return false;
        });
        $row->repeater('parts', 'Parts', function ($part) use (&$contexts) {
            $part->text('name')->readOnly(function ($record) use (&$contexts) {
                $contexts['part'][] = $record;

                return false;
            });
        })->relation('parts');
    });

    return $form;
}
function graphSelectedOwnerValues(string $mode, GraphProduct $product, array $parts): array
{
    $selection = ['id' => (string) $product->id, 'name' => 'selected', 'parts' => $parts];

    return [$mode => $mode === 'products' ? [$selection] : $selection];
}

it('round one resolves descendants of newly associated existing storage owners', function ($mode) {
    $root = GraphRoot::create();
    $previous = GraphRoot::create();
    $product = GraphProduct::create(['root_id' => $previous->id]);
    $retained = $product->parts()->create(['name' => 'old', 'sold' => 23]);
    $removed = $product->parts()->create(['name' => 'removed']);
    $contexts = [];
    $form = graphNewOwnerForm($mode, $contexts);
    graphSave($form, $root, graphSelectedOwnerValues($mode, $product, [graphRow($retained, ['name' => 'updated'])]));
    expect($retained->fresh()->name)->toBe('updated')->and($retained->fresh()->sold)->toBe(23)->and($retained->fresh()->product_id)->toBe($product->id)->and($removed->fresh())->toBeNull();
    expect($mode === 'owner' ? $root->fresh()->owner_id : $product->fresh()->root_id)->toBe($mode === 'owner' ? $product->id : $root->id);
    expect(collect($contexts['owner'])->every(fn ($record) => $record === null))->toBeTrue();
    expect(collect($contexts['part'])->every(fn ($record) => $record instanceof GraphChild && $record->id === $retained->id))->toBeTrue();
})->with(['owner', 'products']);

it('round one rejects foreign descendants before new owner or sibling mutations', function ($mode) {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $retained = $product->parts()->create(['name' => 'old']);
    $foreign = GraphProduct::create()->parts()->create();
    $contexts = [];
    $writes = [];
    GraphProduct::saving(function ($record) use (&$writes) {
        $writes[] = 'product';
    });
    GraphChild::saving(function ($record) use (&$writes) {
        $writes[] = 'part';
    });
    try {
        expect(fn () => graphSave(graphNewOwnerForm($mode, $contexts), $root, graphSelectedOwnerValues($mode, $product, [graphRow($retained, ['name' => 'bad']), graphRow($foreign)])))->toThrow(ValidationException::class);
        expect($writes)->toBe([])->and($root->fresh()->owner_id)->toBeNull()->and($product->fresh()->root_id)->toBeNull()->and($retained->fresh()->name)->toBe('old');
    } finally {
        GraphProduct::flushEventListeners();
        GraphChild::flushEventListeners();
    }
})->with(['owner', 'products']);

it('round one inventories old descendant files of newly associated storage owners', function ($mode) {
    $root = GraphRoot::create();
    $product = GraphProduct::create();
    $part = $product->parts()->create(['name' => 'files/old.png']);
    $form = graphForm();
    $form->relationPicker($mode, 'Owner', graphSource())->relation($mode)->multiple($mode === 'products')->extra(fn ($row) => $row->repeater('parts', 'Parts', fn ($part) => $part->file('name'))->relation('parts'));
    $root->getConnection()->transaction(function () use ($form, $root, $product, $mode, $part) {
        $plan = (new RelationPlanner)->plan($form, $root, graphSelectedOwnerValues($mode, $product, []), $root);
        expect(collect($plan->inventory()['original'])->contains(fn ($entry) => $entry['owner']?->is($part) && $entry['stored'] === 'files/old.png'))->toBeTrue();
    });
    expect($part->fresh()->name)->toBe('files/old.png');
})->with(['owner', 'products']);

it('round one projects active and inactive scalar dependencies in raw and hook adjusted passes', function ($nested, $active, $hook) {
    $root = GraphRoot::create(['name' => 'disabled', 'sold' => 1]);
    $child = $nested ? $root->children()->create(['name' => 'disabled', 'sold' => 1]) : null;
    $one = GraphProduct::create(['tenant' => 1]);
    $two = GraphProduct::create(['tenant' => 2]);
    $seen = [];
    $form = graphForm();
    $fields = function ($row) use ($nested) {
        $row->text('name');
        $row->number('sold')->enableWhen(Conditions::eq($nested ? Conditions::row('name') : Conditions::root('name'), 'enabled'));
    };
    if ($nested) {
        $form->repeater('children', 'Children', $fields)->relation('children');
    } else {
        $fields($form);
    }
    $form->select('code')->remote(OptionSource::make(function ($context) use (&$seen) {
        $seen[] = $context->dependencies['tenant'];

        return GraphProduct::where('tenant', $context->dependencies['tenant']);
    })->label('name'), ['tenant' => Conditions::root($nested ? 'children.0.sold' : 'sold')]);
    $submitted = ['name' => $active && ! $hook ? 'enabled' : 'disabled', 'sold' => 2];
    $values = ($nested ? ['children' => [graphRow($child, $submitted)]] : $submitted) + ['code' => (string) ($active && ! $hook ? $two->id : $one->id)];
    if ($hook) {
        $form->saving(function ($record, &$values) use ($nested, $active, $one, $two) {
            $target = ['name' => $active ? 'enabled' : 'disabled', 'sold' => 2];
            if ($nested) {
                $values['children'][0] = array_replace($values['children'][0], $target);
            } else {
                $values = array_replace($values, $target);
            }
            $values['code'] = (string) ($active ? $two->id : $one->id);
        });
    }
    graphSave($form, $root, $values);
    expect($seen)->toBe($hook && $active ? [1, 2] : [$active ? 2 : 1, $active ? 2 : 1]);
    expect(($child ?? $root)->fresh()->sold)->toBe($active ? 2 : 1)->and($root->fresh()->code)->toBe((string) ($active ? $two->id : $one->id));
})->with([false, true])->with([false, true])->with([false, true]);

it('round one keeps new association readonly storage authority with null evaluation contexts', function ($mode) {
    $root = GraphRoot::create();
    $product = GraphProduct::create(['name' => 'files/owned.png', 'tenant' => 2]);
    $part = $product->parts()->create(['sold' => 8]);
    $contexts = [];
    $form = graphForm();
    $source = OptionSource::make(GraphProduct::class)->label('name');
    $form->relationPicker($mode, 'Owner', $source)->relation($mode)->multiple($mode === 'products')->extra(function ($row) use (&$contexts, $mode) {
        $row->number('tenant')->readOnly(function ($record) use (&$contexts) {
            $contexts[] = $record;

            return true;
        });
        $row->file('name')->readOnly();
        $row->repeater('parts', 'Parts', fn ($part) => $part->text('name')->required()->showWhen(Conditions::eq(Conditions::root($mode.($mode === 'products' ? '.0' : '').'.tenant'), 2)))->relation('parts');
    });
    $form->select('code')->remote(OptionSource::make(fn ($context) => GraphProduct::where('tenant', $context->dependencies['tenant']))->label('name'), ['tenant' => Conditions::root($mode.($mode === 'products' ? '.0' : '').'.tenant')]);
    $selected = ['id' => (string) $product->id, 'tenant' => 1, 'name' => ['path' => 'foreign.png'], 'parts' => [graphRow($part)]];
    expect(fn () => graphSave($form, $root, [$mode => $mode === 'products' ? [$selected] : $selected, 'code' => (string) $product->id]))->toThrow(ValidationException::class);
    $selected['parts'][0]['name'] = 'part saved';
    graphSave($form, $root, [$mode => $mode === 'products' ? [$selected] : $selected, 'code' => (string) $product->id]);
    expect($product->fresh()->tenant)->toBe(2)->and($product->fresh()->name)->toBe('files/owned.png')->and($part->fresh()->sold)->toBe(8)->and($root->fresh()->code)->toBe((string) $product->id);
    expect($contexts)->not->toBeEmpty()->and(collect($contexts)->every(fn ($record) => $record === null))->toBeTrue();
})->with(['owner', 'products']);

it('round one gives mutating writers real pivot source and JSON carrier targets', function ($create) {
    $root = $create ? null : GraphRoot::create();
    $product = GraphProduct::create();
    $direct = GraphProduct::create();
    $writers = [];
    $evaluations = [];
    $form = graphForm();
    $form->relationPicker('components', 'Components', graphSource())->relation('components')->extra(function ($row) use (&$writers, &$evaluations) {
        $row->number('quantity')->readOnly(function ($record) use (&$evaluations) {
            $evaluations['pivot'][] = $record;

            return false;
        })->saveUsing(function (Model $target, $value) use (&$writers) {
            $writers['pivot'] = [$target::class, $target->exists, $target->getTable()];
            $target->quantity = $value;
        });
    });
    foreach (['owner', 'products'] as $mode) {
        $form->relationPicker($mode, 'Source', graphSource())->relation($mode)->multiple($mode === 'products')->extra(function ($row) use (&$writers, &$evaluations, $mode) {
            $row->text('name')->readOnly(function ($record) use (&$evaluations, $mode) {
                $evaluations[$mode][] = $record;

                return false;
            })->saveUsing(function (Model $target, $value) use (&$writers, $mode) {
                $writers[$mode] = [$target::class, $target->exists, $target->getKey()];
                $target->name = $value;
            });
        });
    }
    $form->repeater('data', 'JSON', function ($row) use (&$writers, &$evaluations) {
        $row->text('name')->readOnly(function ($record) use (&$evaluations) {
            $evaluations['json'][] = $record;

            return false;
        })->saveUsing(function (Model $target, $value) use (&$writers) {
            $writers['json'] = [$target::class, $target->exists, $target instanceof GraphRoot];
            $target->name = $value;
        });
    });
    $result = graphSave($form, $root, ['components' => [['id' => (string) $product->id, 'quantity' => 6]], 'owner' => ['id' => (string) $product->id, 'name' => 'owner writer'], 'products' => [['id' => (string) $direct->id, 'name' => 'direct writer']], 'data' => [['_brume' => ['key' => 'json'], 'name' => 'json writer']]]);
    $saved = GraphRoot::findOrFail($result['id']);
    expect($writers['pivot'])->toBe([Pivot::class, false, 'graph_components'])->and($writers['owner'])->toBe([GraphProduct::class, true, $product->id])->and($writers['products'])->toBe([GraphProduct::class, true, $direct->id]);
    expect($writers['json'][1])->toBeFalse()->and($writers['json'][2])->toBeFalse();
    expect($saved->components()->first()->pivot->quantity)->toBe(6)->and($product->fresh()->name)->toBe('owner writer')->and($direct->fresh()->name)->toBe('direct writer')->and($saved->data[0]['name'])->toBe('json writer');
    foreach (['pivot', 'owner', 'products'] as $mode) {
        expect(collect($evaluations[$mode])->every(fn ($record) => $record === null))->toBeTrue();
    }
    expect(collect($evaluations['json'])->every(fn ($record) => $create ? $record === null : $record === $root))->toBeTrue();
})->with([false, true]);

it('round one resolves newly associated descendant storage before cross row source projection', function () {
    $root = GraphRoot::create();
    $owner = GraphProduct::create(['tenant' => 2]);
    $direct = GraphProduct::create(['tenant' => 1]);
    $part = $direct->parts()->create(['sold' => 2]);
    $form = graphForm();
    $form->relationPicker('owner', 'Owner', OptionSource::make(fn ($context) => GraphProduct::where('tenant', $context->dependencies['tenant']))->label('name'))->relation('owner')->multiple(false)->remote(OptionSource::make(fn ($context) => GraphProduct::where('tenant', $context->dependencies['tenant']))->label('name'), ['tenant' => Conditions::root('products.0.parts.0.sold')]);
    $form->relationPicker('products', 'Products', graphSource())->relation('products')->extra(fn ($row) => $row->repeater('parts', 'Parts', fn ($part) => $part->number('sold')->readOnly())->relation('parts'));
    graphSave($form, $root, ['owner' => ['id' => (string) $owner->id], 'products' => [['id' => (string) $direct->id, 'parts' => [graphRow($part, ['sold' => 1])]]]]);
    expect($root->fresh()->owner_id)->toBe($owner->id)->and($direct->fresh()->root_id)->toBe($root->id)->and($part->fresh()->sold)->toBe(2);
});

class GraphStringKeyRoot extends GraphRoot
{
    public function components()
    {
        return $this->belongsToMany(CodeItem::class, 'graph_string_components', 'root_id', 'product_code')->withPivot(['quantity', 'sold']);
    }
}

it('round one preserves exact string primary keys in pivot writes updates and detach', function () {
    $root = GraphStringKeyRoot::create();
    foreach (['02', '2'] as $code) {
        CodeItem::create(['code' => $code, 'name' => $code]);
    }
    $form = Form::make(GraphStringKeyRoot::class)->urls(fn ($r) => ['edit' => '/roots/'.$r->id]);
    $field = $form->relationPicker('components', 'Components', OptionSource::make(CodeItem::class)->label('name'))->relation('components')->extra(fn ($row) => $row->number('quantity'));
    graphSave($form, $root, ['components' => [['id' => '02', 'quantity' => 3], ['id' => '2', 'quantity' => 5]]]);
    expect(collect($field->valueFor($root))->keyBy('id')->get('02')['quantity'])->toBe(3)->and($root->components()->count())->toBe(2);
    $root->components()->updateExistingPivot('02', ['sold' => 17]);
    graphSave($form, $root, ['components' => [['id' => '02', 'quantity' => 7]]]);
    expect($field->valueFor($root))->toBe([['id' => '02', 'quantity' => 7]])->and($root->components()->first()->pivot->sold)->toBe(17);
    graphSave($form, $root, ['components' => []]);
    expect($root->getConnection()->table('graph_string_components')->count())->toBe(0);
});

it('round one restores inactive authority when the saving hook disables an active scalar', function ($nested) {
    $root = GraphRoot::create(['name' => 'disabled', 'sold' => 1]);
    $child = $nested ? $root->children()->create(['name' => 'disabled', 'sold' => 1]) : null;
    $one = GraphProduct::create(['tenant' => 1]);
    $two = GraphProduct::create(['tenant' => 2]);
    $seen = [];
    $form = graphForm();
    $fields = function ($row) use ($nested) {
        $row->text('name');
        $row->number('sold')->enableWhen(Conditions::eq($nested ? Conditions::row('name') : Conditions::root('name'), 'enabled'));
    };
    if ($nested) {
        $form->repeater('children', 'Children', $fields)->relation('children');
    } else {
        $fields($form);
    }
    $form->select('code')->remote(OptionSource::make(function ($context) use (&$seen) {
        $seen[] = $context->dependencies['tenant'];

        return GraphProduct::where('tenant', $context->dependencies['tenant']);
    })->label('name'), ['tenant' => Conditions::root($nested ? 'children.0.sold' : 'sold')]);
    $form->saving(function ($record, &$values) use ($nested, $one) {
        if ($nested) {
            $values['children'][0]['name'] = 'disabled';
        } else {
            $values['name'] = 'disabled';
        }
        $values['code'] = (string) $one->id;
    });
    $draft = ['name' => 'enabled', 'sold' => 2];
    graphSave($form, $root, ($nested ? ['children' => [graphRow($child, $draft)]] : $draft) + ['code' => (string) $two->id]);
    expect($seen)->toBe([2, 1])->and(($child ?? $root)->fresh()->sold)->toBe(1)->and($root->fresh()->code)->toBe((string) $one->id);
})->with([false, true]);

class GraphReaderProduct extends GraphProduct
{
    protected $casts = ['data' => 'array', 'stored' => 'array'];
}
class GraphReaderRoot extends GraphRoot
{
    public function owner()
    {
        return $this->belongsTo(GraphReaderProduct::class, 'owner_id');
    }

    public function products()
    {
        return $this->hasMany(GraphReaderProduct::class, 'root_id');
    }
}

it('round two separates JSON container reader context from newly associated storage', function ($mode, $creating) {
    Exceptions::fake();
    $root = $creating ? null : GraphReaderRoot::create();
    $product = GraphReaderProduct::create(['data' => [], 'stored' => [['_brume' => ['key' => 'owned'], 'name' => 'authoritative', 'opaque' => (object) [], 'list' => []]]]);
    $readers = [];
    $jsonContexts = [];
    $writers = [];
    $form = Form::make(GraphReaderRoot::class)->urls(fn ($record) => ['edit' => '/roots/'.$record->id]);
    $form->relationPicker($mode, 'Owner', OptionSource::make(GraphReaderProduct::class)->label('name'))->relation($mode)->multiple($mode === 'products')->extra(function ($row) use (&$readers, &$jsonContexts, &$writers) {
        $row->repeater('data', 'JSON', function ($json) use (&$jsonContexts) {
            $json->text('name')->readOnly(function (?GraphReaderRoot $context) use (&$jsonContexts) {
                $jsonContexts[] = $context;

                return false;
            });
            $json->repeater('nested', 'Nested', fn ($nested) => $nested->text('name'))->value(function (?GraphReaderRoot $context) {
                return [];
            })->readOnly(function (?GraphReaderRoot $context) use (&$jsonContexts) {
                $jsonContexts[] = $context;

                return false;
            });
        })->value(function (?Model $context) use (&$readers) {
            $readers[] = $context;

            return [];
        })->saveUsing(function (Model $target, $value) use (&$writers) {
            $writers[] = [$target::class, $target->getKey(), $target->exists];
            $target->data = $value;
        });
        $row->repeater('stored', 'Stored', function ($json) {
            $json->text('name')->readOnly();
            $json->component('opaque', 'Opaque', 'Json')->readOnly();
            $json->component('list', 'List', 'Json')->readOnly();
        });
    });
    $selected = ['id' => (string) $product->id, 'data' => [['_brume' => ['key' => 'new'], 'name' => 'saved', 'nested' => [['_brume' => ['key' => 'nested'], 'name' => 'nested saved']]]], 'stored' => [['_brume' => ['key' => 'owned'], 'name' => 'forged', 'opaque' => [], 'list' => (object) []]]];
    $result = graphSave($form, $root, [$mode => $mode === 'products' ? [$selected] : $selected]);
    $savedRoot = GraphReaderRoot::findOrFail($result['id']);
    $saved = $product->fresh();
    expect($mode === 'owner' ? $savedRoot->owner_id : $saved->root_id)->toBe($mode === 'owner' ? $product->id : $savedRoot->id);
    expect($saved->data[0]['name'])->toBe('saved')->and($saved->data[0]['nested'][0]['name'])->toBe('nested saved');
    expect($saved->stored[0]['name'])->toBe('authoritative');
    $raw = json_decode($saved->getRawOriginal('stored'));
    expect($raw[0]->opaque)->toBeInstanceOf(stdClass::class)->and($raw[0]->list)->toBe([]);
    // The save itself never reads the newly associated storage through the reader: a null association context keeps
    // Field::valueFor(null)'s default. The only reads are the operation log's snapshot of the saved record, which calls
    // the reader as the edit page does, with the associated row (never null or the root).
    expect($readers)->not->toBeEmpty()
        ->and(collect($readers)->every(fn ($context) => $context instanceof GraphReaderProduct && $context->id === $product->id))->toBeTrue()
        ->and($writers)->toBe([[GraphReaderProduct::class, $product->id, true]]);
    Exceptions::assertNothingReported();
    expect($jsonContexts)->not->toBeEmpty()->and(collect($jsonContexts)->every(fn ($context) => $context === $root))->toBeTrue();
    // The same contexts the edit page passes when it renders the saved record.
    $logged = collect($readers)->map(fn (Model $context) => [$context::class, $context->getKey()])->all();
    $readers = [];
    $form->submitTo('put', '/roots')->optionsUrl('/roots/options')->forRecord($savedRoot)->toSchema(Request::create('/'));
    expect(collect($readers)->map(fn (Model $context) => [$context::class, $context->getKey()])->all())->toBe($logged);
})->with(['owner', 'products'])->with([false, true]);

it('persists 101 eligible picker selections and hydrates them in bounded transport batches', function () {
    $root = GraphRoot::create();
    $ids = [];
    for ($i = 1; $i <= 101; $i++) {
        $ids[] = (string) GraphProduct::create(['name' => 'Batch '.$i, 'tenant' => 1, 'active' => true])->id;
    }
    $form = graphForm();
    $source = graphSource();
    $form->relationPicker('products', 'Products', $source)->relation('products');
    graphSave($form, $root, ['products' => array_map(fn ($id) => ['id' => $id], $ids)]);
    expect($root->products()->count())->toBe(101);
    $context = new OptionContext($root);
    expect(fn () => $source->response($context, ['value' => $ids], true))->toThrow(ValidationException::class);
    $labels = [];
    foreach (array_chunk($ids, 100) as $batch) {
        $labels = [...$labels, ...$source->response($context, ['value' => $batch], true)['data']];
    }
    expect(array_column($labels, 'value'))->toBe($ids);
});

it('JSON picker stores selected ids with extras in an array cast and reads them back', function () {
    $root = GraphRoot::create();
    $a = GraphProduct::create();
    $b = GraphProduct::create();
    $form = graphForm();
    $form->relationPicker('data', 'Gifts', graphSource())->extra(fn ($row) => $row->number('quantity')->required());
    graphSave($form, $root, ['data' => [['id' => (string) $b->id, 'quantity' => 3], ['id' => (string) $a->id, 'quantity' => 2]]]);
    expect(json_decode($root->fresh()->getRawOriginal('data'), true))->toBe([['id' => (string) $b->id, 'quantity' => 3], ['id' => (string) $a->id, 'quantity' => 2]]);
    expect($form->fields()['data']->valueFor($root->fresh()))->toBe([['id' => (string) $b->id, 'quantity' => 3], ['id' => (string) $a->id, 'quantity' => 2]]);
    graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'quantity' => 4]]]);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([['id' => (string) $a->id, 'quantity' => 4]]));
    graphSave($form, $root, ['data' => []]);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([]));
});

it('JSON picker validates eligibility, extras and identity before writing', function () {
    $root = GraphRoot::create(['data' => []]);
    $a = GraphProduct::create();
    $foreign = GraphProduct::create(['tenant' => 2]);
    $form = graphForm();
    $form->relationPicker('data', 'Gifts', graphSource())->extra(fn ($row) => $row->number('quantity')->required());
    expect(fn () => graphSave($form, $root, ['data' => [['id' => (string) $foreign->id, 'quantity' => 1]]]))->toThrow(ValidationException::class);
    expect(fn () => graphSave($form, $root, ['data' => [['id' => (string) $a->id]]]))->toThrow(ValidationException::class);
    expect(fn () => graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'quantity' => 1], ['id' => (string) $a->id, 'quantity' => 2]]]))->toThrow(ValidationException::class);
    expect(fn () => graphSave($form, $root, ['data' => [['quantity' => 1]]]))->toThrow(ValidationException::class);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([]));
});

it('single JSON picker stores one object or null', function () {
    $root = GraphRoot::create();
    $a = GraphProduct::create();
    $form = graphForm();
    $form->relationPicker('data', 'Owner', graphSource())->multiple(false)->extra(fn ($row) => $row->text('note'));
    graphSave($form, $root, ['data' => ['id' => (string) $a->id, 'note' => 'hi']]);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted(['id' => (string) $a->id, 'note' => 'hi']));
    expect($form->fields()['data']->valueFor($root->fresh()))->toBe(['id' => (string) $a->id, 'note' => 'hi']);
    graphSave($form, $root, ['data' => null]);
    expect($root->fresh()->data)->toBeNull();
});

it('JSON picker keeps undeclared stored keys of kept selections and readonly extras', function () {
    $a = GraphProduct::create();
    $b = GraphProduct::create();
    $root = GraphRoot::create(['data' => [['id' => (string) $a->id, 'quantity' => 1, 'sold' => 9, 'locked' => 'x']]]);
    $form = graphForm();
    $form->relationPicker('data', 'Gifts', graphSource())->extra(function ($row) {
        $row->number('quantity')->required();
        $row->text('locked')->readOnly();
    });
    graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'quantity' => 5, 'locked' => 'changed'], ['id' => (string) $b->id, 'quantity' => 2]]]);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([
        ['id' => (string) $a->id, 'quantity' => 5, 'sold' => 9, 'locked' => 'x'],
        ['id' => (string) $b->id, 'quantity' => 2],
    ]));
});

it('JSON picker nests inside a JSON repeater row', function () {
    $root = GraphRoot::create();
    $a = GraphProduct::create();
    $form = graphForm();
    $form->repeater('data', 'Tiers', function ($tier) {
        $tier->text('name')->required();
        $tier->relationPicker('gifts', 'Gifts', graphSource())->extra(fn ($gift) => $gift->number('quantity')->required());
    });
    graphSave($form, $root, ['data' => [['_brume' => ['key' => 'new-1'], 'name' => 'First', 'gifts' => [['id' => (string) $a->id, 'quantity' => 2]]]]]);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([['_brume' => ['key' => 'new-1'], 'name' => 'First', 'gifts' => [['id' => (string) $a->id, 'quantity' => 2]]]]));
    expect($form->fields()['data']->valueFor($root->fresh()))->toBe([['_brume' => ['key' => 'new-1'], 'name' => 'First', 'gifts' => [['id' => (string) $a->id, 'quantity' => 2]]]]);
});

it('JSON picker rejects relation descendants and still requires a declared JSON owner shape', function () {
    $form = graphForm();
    $form->relationPicker('data', 'Gifts', graphSource())->extra(fn ($row) => $row->repeater('children', 'Children', fn ($child) => $child->text('name'))->relation('children'));
    expect(fn () => new DeclarationRegistry($form->fields(), new GraphRoot))->toThrow(InvalidArgumentException::class, 'An Eloquent relation requires a model owner, not a JSON row.');
});

it('inactive or readonly JSON pickers keep their stored selections exactly', function (string $mode) {
    $a = GraphProduct::create();
    $b = GraphProduct::create();
    $stored = [['id' => (string) $a->id, 'quantity' => 1, 'sold' => 9]];
    $root = GraphRoot::create(['data' => $stored, 'sold' => 0]);
    $form = graphForm();
    $form->number('sold');
    $picker = $form->relationPicker('data', 'Gifts', graphSource())->extra(fn ($row) => $row->number('quantity'));
    match ($mode) {
        'hidden' => $picker->showWhen(Conditions::eq(Conditions::root('sold'), 1)),
        'disabled' => $picker->enableWhen(Conditions::eq(Conditions::root('sold'), 1)),
        'readonly' => $picker->readOnly(),
    };
    graphSave($form, $root, ['sold' => 0, 'data' => [['id' => (string) $b->id, 'quantity' => 7]]]);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted($stored));
})->with(['hidden', 'disabled', 'readonly']);

it('JSON picker selections drive row and root conditions', function () {
    $a = GraphProduct::create();
    $root = GraphRoot::create();
    $form = graphForm();
    $form->relationPicker('data', 'Gifts', graphSource())->extra(function ($row) {
        $row->switch('limited')->default(false);
        $row->number('limit')->required()->showWhen(Conditions::eq(Conditions::row('limited'), true));
    });
    $form->text('code')->required()->showWhen(Conditions::not(Conditions::empty(Conditions::root('data'))));
    expect(fn () => graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'limited' => true]], 'code' => 'x']))->toThrow(ValidationException::class);
    expect(fn () => graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'limited' => false]]]))->toThrow(ValidationException::class);
    graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'limited' => false, 'limit' => 99]], 'code' => 'x']);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([['id' => (string) $a->id, 'limited' => false]]))->and($root->fresh()->code)->toBe('x');
    graphSave($form, $root, ['data' => [['id' => (string) $a->id, 'limited' => true, 'limit' => 3]], 'code' => 'x']);
    expect(jsonKeysSorted($root->fresh()->data))->toBe(jsonKeysSorted([['id' => (string) $a->id, 'limited' => true, 'limit' => 3]]));
});

function graphUniqueError(Form $form, GraphRoot $root, array $values, string $path): void
{
    try {
        graphSave($form, $root, $values);
        test()->fail("Expected duplicate at $path");
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey($path);
    }
}

it('checks relation uniqueness before a sibling write and permits a corrected retry', function (bool $local) {
    $root = GraphRoot::create();
    $another = GraphRoot::create();
    $foreign = $another->children()->create(['name' => 'foreign']);
    $mine = $root->children()->create(['name' => 'mine']);
    $form = graphForm();
    $form->repeater('children', 'Children', function ($row) use ($local) {
        $local ? $row->text('name')->uniqueWithinParent() : $row->text('name')->unique();
    })->relation('children');
    $new = fn ($value) => ['_brume' => ['key' => 'new'], 'name' => $value];
    $submit = fn ($v) => ['children' => [graphRow($mine, ['name' => 'changed']), $new($v)]];
    graphUniqueError($form, $root, $submit('changed'), 'children.1.name');
    graphUniqueError($form, $root, $submit('mine'), 'children.1.name');
    if (! $local) {
        graphUniqueError($form, $root, $submit('foreign'), 'children.1.name');
    }
    expect($mine->fresh()->name)->toBe('mine')->and($root->children()->count())->toBe(1);
    $value = $local ? 'foreign' : 'fresh';
    graphSave($form, $root, ['children' => [graphRow($mine, ['name' => 'mine']), $new($value)]]);
    expect($root->children()->orderBy('id')->pluck('name')->all())->toBe(['mine', $value])
        ->and($foreign->fresh()->name)->toBe('foreign');
})->with([false, true]);

it('uses the immediate parent for nested unique rules across siblings', function (bool $local) {
    $root = GraphRoot::create();
    $one = $root->children()->create();
    $two = $root->children()->create();
    $form = graphForm();
    $form->repeater('children', 'Children', function ($row) use ($local) {
        $row->repeater('parts', 'Parts', function ($part) use ($local) {
            $local ? $part->text('name')->uniqueWithinParent() : $part->text('name')->unique('graph_children', 'name');
        })->relation('children');
    })->relation('children');
    $rows = fn ($owner) => graphRow($owner, ['parts' => [['_brume' => ['key' => 'part'], 'name' => 'shared']]]);
    $input = ['children' => [$rows($one), $rows($two)]];
    if (! $local) {
        graphUniqueError($form, $root, $input, 'children.1.parts.0.name');
        expect($one->children()->count())->toBe(0);
    } else {
        graphSave($form, $root, $input);
        expect($one->children()->value('name'))->toBe('shared')->and($two->children()->value('name'))->toBe('shared');
    }
})->with([false, true]);

it('uses the selected model key on both new and existing direct and belongsTo extras', function (string $name) {
    $root = GraphRoot::create();
    $product = GraphProduct::create(['name' => 'self']);
    GraphProduct::create(['name' => 'taken']);
    $form = graphForm();
    $form->relationPicker($name, 'Product', graphSource())->relation($name)->multiple($name !== 'owner')->extra(fn ($row) => $row->text('name')->unique());
    $values = function ($v) use ($name, $product) {
        $row = ['id' => (string) $product->id, 'name' => $v];

        return [$name => $name === 'owner' ? $row : [$row]];
    };
    graphSave($form, $root, $values('self'));
    graphSave($form, $root, $values('self'));
    graphUniqueError($form, $root, $values('taken'), $name === 'owner' ? 'owner.name' : 'products.0.name');
    expect($product->fresh()->name)->toBe('self');
})->with(['owner', 'products']);

it('excludes only the matched pivot or intermediary row for unique extras', function (string $name, bool $local) {
    $root = GraphRoot::create();
    $other = GraphRoot::create();
    $one = GraphProduct::create();
    $two = GraphProduct::create();
    $form = graphForm();
    $picker = $form->relationPicker($name, 'Products', graphSource())->relation($name);
    if ($name === 'gifts') {
        $picker->associateBy('product_id');
    }
    $picker->extra(function ($row) use ($local) {
        $local ? $row->number('quantity')->uniqueWithinParent() : $row->number('quantity')->unique();
    });
    $row = fn ($product, $qty) => ['id' => (string) $product->id, 'quantity' => $qty];
    graphSave($form, $root, [$name => [$row($one, 3)]]);
    graphSave($form, $root, [$name => [$row($one, 3)]]);
    graphUniqueError($form, $root, [$name => [$row($one, 5), $row($two, 5)]], $name.'.1.quantity');
    graphUniqueError($form, $root, [$name => [$row($one, 4), $row($two, 3)]], $name.'.1.quantity');
    if ($local) {
        graphSave($form, $other, [$name => [$row($one, 3)]]);
    } else {
        graphUniqueError($form, $other, [$name => [$row($one, 3)]], $name.'.0.quantity');
    }
    $saved = $root->{$name}()->first();
    expect((int) ($name === 'gifts' ? $saved->quantity : $saved->pivot->quantity))->toBe(3);
})->with(['components', 'gifts'])->with([false, true]);

it('does not exempt the JSON owner id from an explicit unique lookup', function (string $kind) {
    $root = GraphRoot::create();
    GraphChild::create(['id' => $root->id, 'name' => 'taken']);
    $form = graphForm();
    $extras = fn ($row) => $row->text('code')->unique('graph_children', 'name');
    if ($kind === 'picker') {
        $form->relationPicker('data', 'Selection', graphSource())->extra($extras);
        $one = ['id' => (string) GraphProduct::create()->id];
        $two = ['id' => (string) GraphProduct::create()->id];
    } else {
        $form->repeater('data', 'Rows', $extras);
        $one = ['_brume' => ['key' => 'one']];
        $two = ['_brume' => ['key' => 'two']];
    }
    graphUniqueError($form, $root, ['data' => [$one + ['code' => 'taken']]], 'data.0.code');
    graphUniqueError($form, $root, ['data' => [$one + ['code' => 'free'], $two + ['code' => 'free']]], 'data.1.code');
    graphSave($form, $root, ['data' => [$one + ['code' => 'free']]]);
    expect($root->fresh()->data[0]['code'])->toBe('free');
})->with(['picker', 'repeater']);

it('keeps unsaved nested owner scopes separate without trusting submitted parent ids', function () {
    $root = GraphRoot::create();
    $form = graphForm();
    $form->repeater('children', 'Children', function ($child) {
        $child->repeater('parts', 'Parts', fn ($part) => $part->text('name')->uniqueWithinParent())->relation('children');
    })->relation('children');
    $part = fn ($key) => ['_brume' => ['key' => $key], 'name' => 'new'];
    $child = fn ($key) => ['_brume' => ['key' => $key], 'parts' => [$part('first')]];
    $bad = $child('B');
    $bad['parts'][] = $part('second');
    graphUniqueError($form, $root, ['children' => [$child('A'), $bad]], 'children.1.parts.1.name');
    expect(GraphChild::count())->toBe(0);
    graphSave($form, $root, ['children' => [$child('A'), $child('B')]]);
    expect(GraphChild::where('name', 'new')->count())->toBe(2);
});

it('checks direct picker extras against siblings and the destination owner', function (bool $local) {
    $root = GraphRoot::create();
    $other = GraphRoot::create();
    $other->products()->create(['name' => 'elsewhere']);
    $one = $root->products()->create(['name' => 'mine']);
    $two = GraphProduct::create(['name' => 'new']);
    $form = graphForm();
    $form->relationPicker('products', 'Products', graphSource())->relation('products')->multiple(true)->extra(function ($row) use ($local) {
        $local ? $row->text('name')->uniqueWithinParent() : $row->text('name')->unique();
    });
    $values = fn ($value) => ['products' => [
        ['id' => (string) $one->id, 'name' => 'changed'],
        ['id' => (string) $two->id, 'name' => $value],
    ]];
    graphUniqueError($form, $root, $values('changed'), 'products.1.name');
    graphUniqueError($form, $root, $values('mine'), 'products.1.name');
    if (! $local) {
        graphUniqueError($form, $root, $values('elsewhere'), 'products.1.name');
    }
    expect($one->fresh()->name)->toBe('mine')->and($root->products()->count())->toBe(1);
    $value = $local ? 'elsewhere' : 'new';
    graphSave($form, $root, $values($value));
    graphSave($form, $root, $values($value));
    expect($root->products()->orderBy('id')->pluck('name')->all())->toBe(['changed', $value]);
})->with([false, true]);

it('does not silently fall back to a global check for rows without a parent key', function (string $name) {
    $root = GraphRoot::create();
    $form = graphForm();
    $extra = fn ($row) => $row->text('name')->uniqueWithinParent();
    if ($name === 'owner') {
        $form->relationPicker('owner', 'Owner', graphSource())->relation('owner')->multiple(false)->extra($extra);
        $input = ['id' => (string) GraphProduct::create()->id, 'name' => 'unique'];
    } else {
        $form->repeater('data', 'Rows', $extra);
        $input = [['_brume' => ['key' => 'new'], 'name' => 'unique']];
    }
    expect(fn () => graphSave($form, $root, [$name => $input]))->toThrow(InvalidArgumentException::class, 'uniqueWithinParent()');
    expect($root->fresh()->getAttribute($name))->toBeNull();
})->with(['owner', 'data']);

it('recreates a hard-deleted child with a new identity and refuses its stale identity', function () {
    $root = GraphRoot::create();
    $form = graphForm();
    $form->repeater('children', 'Children', fn ($row) => $row->text('name'))->relation('children');
    $input = ['children' => [['_brume' => ['key' => 'new'], 'name' => 'child']]];
    graphSave($form, $root, $input);
    $child = $root->children()->firstOrFail();
    graphSave($form, $root, ['children' => []]);
    expect(GraphChild::withoutGlobalScopes()->find($child->id))->toBeNull();
    expect(fn () => graphSave($form, $root, ['children' => [graphRow($child, ['name' => 'expired'])]]))->toThrow(ValidationException::class);
    graphSave($form, $root, $input);
    expect($root->children()->firstOrFail()->id)->not->toBe($child->id);
});
