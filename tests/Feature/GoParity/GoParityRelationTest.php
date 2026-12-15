<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Options\OptionSource;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Golden envelopes, option answers and save answers for brume-go's G5b parity test (brume-go
// dbtest/parity_relations_test.go): one Resource declaring a BelongsTo picker, a BelongsToMany
// picker with an order column and a required extra, a direct HasMany picker, a JSON picker with a
// switch extra and a relation repeater with an order column and distinct titles, over fixed rows,
// time frozen, each variant written to tests/fixtures/go-parity/<variant>.json. Regenerate by
// running this file; brume-go copies the JSON into testdata/laravel/.

class GoParityRelation extends Model
{
    protected $table = 'parity_relations';

    protected $guarded = [];

    public $timestamps = false;

    protected $casts = ['is_bundle' => 'boolean', 'picks' => 'array'];

    public function owner()
    {
        return $this->belongsTo(GoParityRelationProduct::class, 'owner_id');
    }

    public function components()
    {
        return $this->belongsToMany(GoParityRelationProduct::class, 'parity_relation_components', 'relation_id', 'product_id');
    }

    public function members()
    {
        return $this->hasMany(GoParityRelationMember::class, 'relation_id');
    }

    public function items()
    {
        return $this->hasMany(GoParityRelationItem::class, 'relation_id');
    }
}

class GoParityRelationProduct extends Model
{
    protected $table = 'parity_relation_products';

    protected $guarded = [];

    public $timestamps = false;
}

class GoParityRelationMember extends Model
{
    protected $table = 'parity_relation_members';

    protected $guarded = [];

    public $timestamps = false;
}

class GoParityRelationItem extends Model
{
    protected $table = 'parity_relation_items';

    protected $guarded = [];

    public $timestamps = false;
}

class GoParityRelationResource extends Resource
{
    protected string $model = GoParityRelation::class;

    protected string $name = '關聯';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary();
    }

    protected function form(Form $form): void
    {
        $products = OptionSource::make(fn () => GoParityRelationProduct::query()->where('active', true))
            ->label('name')->search(['name', 'sku'])->columns(['sku' => '貨號']);
        $members = OptionSource::make(GoParityRelationMember::class)
            ->label('name')->columns(['code' => '代碼']);

        $form->text('name', '名稱')->required();
        $form->switch('is_bundle', '組合商品')->default(false);
        $form->relationPicker('owner', '負責商品', $products)->relation('owner')->multiple(false);
        $form->relationPicker('components', '組合內容', $products)->relation('components')->orderColumn('position')
            ->showWhen(Conditions::eq(Conditions::root('is_bundle'), true))
            ->extra(fn (Form $extra) => $extra->number('quantity', '數量')->min(1)->required());
        $form->relationPicker('members', '成員', $members)->relation('members');
        $form->relationPicker('picks', '精選', $products)
            ->extra(fn (Form $extra) => $extra->switch('featured', '主打'));
        $form->repeater('items', '明細', function (Form $row) {
            $row->text('title', '標題')->required()->maxLength(50);
        })->relation('items')->orderColumn('position')->distinct('title');
    }
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');

    Schema::create('parity_relation_products', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('sku');
        $table->boolean('active')->default(true);
    });
    Schema::create('parity_relations', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->boolean('is_bundle')->default(false);
        $table->unsignedBigInteger('owner_id')->nullable();
        $table->json('picks')->nullable();
    });
    // The workbench's catalog_product_components, plus a column no field declares.
    Schema::create('parity_relation_components', function (Blueprint $table) {
        $table->unsignedBigInteger('relation_id');
        $table->unsignedBigInteger('product_id');
        $table->unsignedInteger('quantity')->default(1);
        $table->unsignedInteger('position')->default(0);
        $table->string('note')->nullable();
        $table->primary(['relation_id', 'product_id']);
    });
    Schema::create('parity_relation_members', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('code');
        $table->unsignedBigInteger('relation_id')->nullable();
    });
    Schema::create('parity_relation_items', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('relation_id');
        $table->string('title');
        $table->unsignedInteger('position')->default(0);
    });

    DB::table('parity_relation_products')->insert([
        ['name' => 'Alpha', 'sku' => 'A-001', 'active' => true],
        ['name' => 'Beta', 'sku' => 'B-002', 'active' => true],
        ['name' => 'Gamma', 'sku' => 'G-003', 'active' => true],
        ['name' => 'Delta', 'sku' => 'D-004', 'active' => true],
        ['name' => 'Epsilon', 'sku' => 'E-005', 'active' => false],
    ]);
    DB::table('parity_relations')->insert([
        ['name' => 'Bundle', 'is_bundle' => true, 'owner_id' => 1, 'picks' => json_encode([['id' => '3', 'featured' => true]])],
        ['name' => 'Second', 'is_bundle' => false, 'owner_id' => null, 'picks' => null],
    ]);
    DB::table('parity_relation_components')->insert([
        ['relation_id' => 1, 'product_id' => 2, 'quantity' => 2, 'position' => 0, 'note' => '禮盒'],
        ['relation_id' => 1, 'product_id' => 1, 'quantity' => 1, 'position' => 1, 'note' => null],
    ]);
    DB::table('parity_relation_members')->insert([
        ['name' => 'Ann', 'code' => 'M-1', 'relation_id' => 1],
        ['name' => 'Ben', 'code' => 'M-2', 'relation_id' => 1],
        ['name' => 'Cid', 'code' => 'M-3', 'relation_id' => 2],
        ['name' => 'Dee', 'code' => 'M-4', 'relation_id' => null],
    ]);
    DB::table('parity_relation_items')->insert([
        ['relation_id' => 1, 'title' => 'Lid', 'position' => 0],
        ['relation_id' => 1, 'title' => 'Base', 'position' => 1],
        ['relation_id' => 2, 'title' => 'Other', 'position' => 0],
    ]);

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeResource('parity-relations', GoParityRelationResource::class)->names('brume.parity-relations');
        });
    Route::getRoutes()->refreshNameLookups();
});

function goParityRelationWrite(string $variant, mixed $data): void
{
    $dir = dirname(__DIR__, 2).'/fixtures/go-parity';
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents(
        "{$dir}/{$variant}.json",
        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n",
    );
}

/** Every row of the root table and of each child table, ordered. */
function goParityRelationStored(): array
{
    $rows = fn (string $table, array $order) => DB::table($table)->orderBy($order[0])
        ->when(isset($order[1]), fn ($q) => $q->orderBy($order[1]))
        ->when(isset($order[2]), fn ($q) => $q->orderBy($order[2]))
        ->get()->map(fn ($r) => (array) $r)->all();

    return [
        'relations' => array_map(fn (array $r) => ['picks' => $r['picks'] === null ? null : json_decode($r['picks'])] + $r, $rows('parity_relations', ['id'])),
        'components' => $rows('parity_relation_components', ['relation_id', 'position', 'product_id']),
        'members' => $rows('parity_relation_members', ['id']),
        'items' => $rows('parity_relation_items', ['id']),
    ];
}

it('writes the Go relation parity envelope', function (string $variant, string $uri) {
    $this->actingAs(brumeUser(), 'brume');

    $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
    goParityRelationWrite($variant, $envelope);
})->with([
    'form-relations-create' => ['form-relations-create', '/admin/parity-relations/create'],
    'form-relations-edit' => ['form-relations-edit', '/admin/parity-relations/1/edit'],
]);

it('writes the Go relation option answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $requests = [
        'components search page' => '/admin/parity-relations/1/_brume/form-options?field=components&q=a&page=1&per_page=2',
        'components lookup with authority' => '/admin/parity-relations/1/_brume/form-options?field=components&value[]=2&value[]=4&value[]=1',
        'picks lookup with authority' => '/admin/parity-relations/1/_brume/form-options?field=picks&value[]=3&value[]=2',
        'members search on create' => '/admin/parity-relations/_brume/form-options?field=members',
    ];
    $answers = [];
    foreach ($requests as $label => $uri) {
        $response = $this->getJson($uri)->assertOk();
        expect(JsonSchema::errors($response->json(), 'PickerSearchResponse'))->toBe([]);
        $answers[] = ['label' => $label, 'uri' => $uri, 'status' => $response->getStatusCode(), 'body' => json_decode($response->getContent())];
    }
    goParityRelationWrite('options-relations', $answers);
});

// Each edit case PUTs row 1's complete form values as the edit dialog serves them at that moment
// (so a case starts from what the cases before it stored), with the case's change applied. The
// create cases POST the create dialog's values with theirs. Each answer records the status, the
// errors and every row of every table afterwards. A case with `before` first runs that SQL.
it('writes the Go relation validation answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $edit = fn (int $id = 1) => json_decode($this->getJson("/admin/parity-relations/{$id}/edit", ['X-Brume-Form' => '1'])->assertOk()->getContent())->page->values;
    $create = fn () => json_decode($this->getJson('/admin/parity-relations/create', ['X-Brume-Form' => '1'])->assertOk()->getContent())->page->values;
    $row = fn (string $key, string $title) => (object) ['_brume' => (object) ['key' => $key], 'title' => $title];

    $cases = [
        'complete' => fn ($p) => null,
        'reorder components and change a quantity' => function ($p) {
            $p->components = array_reverse($p->components);
            $p->components[0]->quantity = 5;
        },
        'reorder items' => function ($p) {
            $p->items = array_reverse($p->items);
        },
        'rename an item and add one' => function ($p) use ($row) {
            $p->items[0]->title = 'Lid 2';
            $p->items[] = $row('new-a', 'Handle');
        },
        'remove an item' => function ($p) {
            array_splice($p->items, 1, 1);
        },
        'remove a component' => function ($p) {
            array_splice($p->components, 0, 1);
        },
        'containers omitted' => function ($p) {
            unset($p->components, $p->items, $p->members, $p->picks);
        },
        'inactive components ignored' => function ($p) {
            $p->is_bundle = false;
            $p->components = [(object) ['id' => '4', 'quantity' => 9]];
        },
        'components shown again' => function ($p) {
            $p->is_bundle = true;
        },
        'foreign item id' => function ($p) {
            $p->items[0]->_brume->id = '3';
        },
        'item id "007"' => function ($p) {
            $p->items[0]->_brume->id = '007';
        },
        'component id "007"' => function ($p) {
            $p->components[0]->id = '007';
        },
        'component int id' => function ($p) {
            $p->components[0]->id = (int) $p->components[0]->id;
        },
        'duplicate component' => function ($p) {
            $p->components[] = clone $p->components[0];
        },
        'component not eligible' => function ($p) {
            $p->components[] = (object) ['id' => '5', 'quantity' => 1];
        },
        'component quantity missing' => function ($p) {
            $p->components[] = (object) ['id' => '3'];
        },
        'duplicate item title' => function ($p) use ($row) {
            $p->items[] = $row('new-b', $p->items[0]->title);
        },
        'move and deselect members' => function ($p) {
            $p->members = [(object) ['id' => '3'], (object) ['id' => '2']];
        },
        'member not found' => function ($p) {
            $p->members[] = (object) ['id' => '99'];
        },
        'change picks' => function ($p) {
            $p->picks = [(object) ['id' => '4', 'featured' => false], (object) ['id' => '3', 'featured' => true]];
        },
        'pick not eligible' => function ($p) {
            $p->picks = [(object) ['id' => '5', 'featured' => false]];
        },
        'set owner' => function ($p) {
            $p->owner = (object) ['id' => '4'];
        },
        'owner as a list' => function ($p) {
            $p->owner = [(object) ['id' => '4']];
        },
        'clear owner' => function ($p) {
            $p->owner = null;
        },
        'remove every component' => function ($p) {
            $p->components = [];
        },
        'items as an object' => function ($p) {
            $p->items = (object) [];
        },
    ];

    $answers = [];
    $record = function (string $label, string $method, string $uri, object $payload, ?string $before = null) use (&$answers) {
        if ($before !== null) {
            DB::statement($before);
        }
        $response = $this->call($method, $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['values' => $payload]));
        $answers[] = [
            'label' => $label,
            'before' => $before,
            'method' => $method,
            'uri' => $uri,
            'payload' => $payload,
            'status' => $response->getStatusCode(),
            'errors' => $response->getStatusCode() === 422 ? json_decode($response->getContent())->errors : null,
            'stored' => goParityRelationStored(),
        ];
    };
    foreach ($cases as $label => $change) {
        $payload = $edit();
        $change($payload);
        $record($label, 'PUT', '/admin/parity-relations/1', $payload);
    }

    $payload = $create();
    $payload->name = 'Created';
    $payload->is_bundle = true;
    $payload->owner = (object) ['id' => '2'];
    $payload->components = [(object) ['id' => '3', 'quantity' => 4], (object) ['id' => '1', 'quantity' => 1]];
    $payload->members = [(object) ['id' => '4']];
    $payload->picks = [(object) ['id' => '2', 'featured' => true]];
    $payload->items = [$row('new-1', 'First'), $row('new-2', 'Second')];
    $record('create with children', 'POST', '/admin/parity-relations', $payload);

    $payload = $create();
    $payload->name = 'Refused';
    $payload->items = [(object) ['_brume' => (object) ['key' => 'record:1', 'id' => '1'], 'title' => 'Stolen']];
    $record('create with an item id', 'POST', '/admin/parity-relations', $payload);

    // Selections a record already holds whose rows have since left the option source: record 3's
    // owner and pick (product 2) and one of its components (product 1).
    $before = 'UPDATE parity_relation_products SET active = 0 WHERE id IN (1, 2)';
    $record('kept selections no longer eligible', 'PUT', '/admin/parity-relations/3', $edit(3), $before);

    goParityRelationWrite('validate-relations', $answers);
    expect(array_column($answers, 'status'))->each->toBeIn([200, 201, 422]);
});
