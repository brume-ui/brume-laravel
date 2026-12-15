<?php

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Golden envelopes and reorder answers for brume-go's G5c parity test (brume-go
// dbtest/parity_ordering_test.go): an orderable() list and a treeView() list (maxDepth 3, roots
// stored as 0, an orphan and a row at level 4) over fixed rows, time frozen, each variant written
// to tests/fixtures/go-parity/<variant>.json. Regenerate by running this file; brume-go copies the
// JSON into testdata/laravel/.

class GoParitySorted extends Model
{
    protected $table = 'parity_sorted';

    protected $guarded = [];

    public $timestamps = false;
}

class GoParityTreeNode extends Model
{
    protected $table = 'parity_tree';

    protected $guarded = [];

    public $timestamps = false;
}

class GoParitySortedResource extends Resource
{
    protected string $model = GoParitySorted::class;

    protected string $name = '排序';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary();
        $grid->column('sort', '排序');
        $grid->orderable('sort')->perPage(3);
    }

    protected function form(Form $form): void
    {
        $form->text('name', '名稱')->required();
    }
}

class GoParityTreeResource extends Resource
{
    protected string $model = GoParityTreeNode::class;

    protected string $name = '分類樹';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary();
        $grid->treeView('parent_id', 'position', maxDepth: 3, root: 0);
    }

    protected function form(Form $form): void
    {
        $form->text('name', '名稱')->required();
        $form->select('parent_id', '上層')->options([
            0 => '（頂層）', 1 => 'Root A', 2 => 'Root B', 3 => 'A1', 4 => 'A2', 5 => 'A1a', 6 => 'Deep', 7 => 'Orphan', 8 => 'B1',
        ]);
    }
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');

    Schema::create('parity_sorted', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->unsignedInteger('sort')->nullable();
    });
    Schema::create('parity_tree', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->unsignedBigInteger('parent_id')->default(0);
        $table->unsignedInteger('position')->nullable();
    });

    // In order: Beta, Delta, Alpha, Eta, Epsilon, then Gamma and Zeta (NULL, by id).
    DB::table('parity_sorted')->insert([
        ['name' => 'Alpha', 'sort' => 3],
        ['name' => 'Beta', 'sort' => 1],
        ['name' => 'Gamma', 'sort' => null],
        ['name' => 'Delta', 'sort' => 2],
        ['name' => 'Epsilon', 'sort' => 5],
        ['name' => 'Zeta', 'sort' => null],
        ['name' => 'Eta', 'sort' => 4],
    ]);
    // Roots stored as 0; Deep is at level 4 (older data, deeper than maxDepth); Orphan's parent
    // 99 does not exist, so it shows as a root; B1 has no position yet.
    DB::table('parity_tree')->insert([
        ['name' => 'Root A', 'parent_id' => 0, 'position' => 1],
        ['name' => 'Root B', 'parent_id' => 0, 'position' => 2],
        ['name' => 'A1', 'parent_id' => 1, 'position' => 1],
        ['name' => 'A2', 'parent_id' => 1, 'position' => 2],
        ['name' => 'A1a', 'parent_id' => 3, 'position' => 1],
        ['name' => 'Deep', 'parent_id' => 5, 'position' => 1],
        ['name' => 'Orphan', 'parent_id' => 99, 'position' => 3],
        ['name' => 'B1', 'parent_id' => 2, 'position' => null],
    ]);

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeResource('parity-sorted', GoParitySortedResource::class)->names('brume.parity-sorted');
            Route::brumeResource('parity-tree', GoParityTreeResource::class)->names('brume.parity-tree');
        });
    Route::getRoutes()->refreshNameLookups();
});

function goParityOrderingWrite(string $variant, mixed $data): void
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

/** The grid's rows by id: the order value, and for the tree the parent. */
function goParityOrderingStored(string $grid): array
{
    return $grid === 'sorted'
        ? DB::table('parity_sorted')->orderBy('id')->get(['id', 'sort'])->map(fn ($r) => (array) $r)->all()
        : DB::table('parity_tree')->orderBy('id')->get(['id', 'parent_id', 'position'])->map(fn ($r) => (array) $r)->all();
}

it('writes the Go ordering parity envelope', function (string $variant, string $uri, ?array $permissions) {
    $this->actingAs($permissions === null ? brumeUser() : brumeUserWith($permissions), 'brume');

    $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
    goParityOrderingWrite($variant, $envelope);
})->with([
    'ordering-list' => ['ordering-list', '/admin/parity-sorted', null],
    'ordering-list-readonly' => ['ordering-list-readonly', '/admin/parity-sorted', ['parity-sorted.view']],
    'ordering-tree' => ['ordering-tree', '/admin/parity-tree', null],
    'ordering-tree-readonly' => ['ordering-tree-readonly', '/admin/parity-tree', ['parity-tree.view']],
]);

it('writes the Go 新增子項 create dialog', function () {
    $this->actingAs(brumeUser(), 'brume');

    $envelope = $this->getJson('/admin/parity-tree/create?_brume_parent=3', ['X-Brume-Form' => '1'])->assertOk()->json();

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([])
        ->and($envelope['page']['values']['parent_id'])->toBe('3');
    goParityOrderingWrite('form-tree-create-child', $envelope);
});

it('writes the Go 調整順序 items', function () {
    $this->actingAs(brumeUser(), 'brume');

    $response = $this->getJson('/admin/parity-sorted/_brume/reorder')->assertOk();

    expect(JsonSchema::errors($response->json(), 'ReorderItemsResponse'))->toBe([]);
    goParityOrderingWrite('reorder-items', json_decode($response->getContent()));
});

// Each case POSTs its payload to the grid's reorder endpoint, in order, on the same rows (so a
// case starts from what the cases before it stored), and records the status, the body and the
// grid's rows afterwards. Reorderer::MAX_ITEMS is a constant, so "too many ids" is not here.
it('writes the Go reorder answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $cases = [
        // The list, starting as Beta(2), Delta(4), Alpha(1), Eta(7), Epsilon(5), Gamma(3), Zeta(6).
        ['move after', 'sorted', ['id' => 3, 'after' => 2]],
        ['move before', 'sorted', ['id' => 6, 'before' => 2]],
        ['move to the end', 'sorted', ['id' => 2]],
        ['the undo', 'sorted', ['id' => 2, 'before' => 3]],
        ['id "007" after "005"', 'sorted', ['id' => '007', 'after' => '005']],
        ['row not in the list', 'sorted', ['id' => 99, 'after' => 1]],
        ['anchor not in the list', 'sorted', ['id' => 1, 'before' => 99]],
        ['ids', 'sorted', ['ids' => [1, 2, 3, 4, 5, 6, 7]]],
        ['ids as strings', 'sorted', ['ids' => ['7', '6', '5', '4', '3', '2', '1']]],
        ['ids missing a row', 'sorted', ['ids' => [1, 2, 3]]],
        ['ids with a duplicate', 'sorted', ['ids' => [1, 1, 2, 3, 4, 5, 6]]],
        ['ids with an unknown row', 'sorted', ['ids' => [1, 2, 3, 4, 5, 6, 7, 99]]],
        ['ids empty', 'sorted', ['ids' => []]],
        ['ids on a tree', 'tree', ['ids' => [1, 2]]],
        ['ids not a list', 'sorted', ['ids' => 'x']],
        ['ids as an object', 'sorted', ['ids' => ['a' => 1]]],
        ['ids null', 'sorted', ['ids' => null]],
        ['an invalid id in ids', 'sorted', ['ids' => [1, 'x']]],
        ['both anchors', 'sorted', ['id' => 1, 'before' => 2, 'after' => 3]],
        ['parent on a list', 'sorted', ['id' => 1, 'parent' => null]],
        ['no parent on a tree', 'tree', ['id' => 3]],
        ['no id', 'sorted', ['after' => 1]],
        ['invalid id', 'sorted', ['id' => 'x', 'after' => 1]],
        ['id 1.5', 'sorted', ['id' => 1.5]],
        ['invalid anchor', 'sorted', ['id' => 1, 'after' => 'x']],
        ['anchor is the row', 'sorted', ['id' => 1, 'before' => '001']],
        ['invalid parent', 'tree', ['id' => 3, 'parent' => 'x']],
        ['parent is the row', 'tree', ['id' => 3, 'parent' => 3]],
        // The tree: Root A(1) [A1(3) [A1a(5) [Deep(6)]], A2(4)], Root B(2) [B1(8)], Orphan(7).
        ['tree: within siblings', 'tree', ['id' => 4, 'parent' => 1, 'before' => 3]],
        ['tree: the undo', 'tree', ['id' => 4, 'parent' => 1, 'after' => 3]],
        ['tree: reparent', 'tree', ['id' => 8, 'parent' => 1, 'after' => 3]],
        ['tree: to the top level', 'tree', ['id' => 4, 'parent' => null, 'before' => 2]],
        ['tree: the orphan among the roots', 'tree', ['id' => 7, 'parent' => null, 'before' => 1]],
        ['tree: a root under another', 'tree', ['id' => 2, 'parent' => 7]],
        ['tree: under a descendant', 'tree', ['id' => 1, 'parent' => 5]],
        ['tree: deeper than maxDepth', 'tree', ['id' => 3, 'parent' => 2]],
        ['tree: the level-4 row in place', 'tree', ['id' => 6, 'parent' => 5]],
        ['tree: the level-4 row to the top level', 'tree', ['id' => 6, 'parent' => null, 'after' => 1]],
        ['tree: anchor under another parent', 'tree', ['id' => 3, 'parent' => 1, 'before' => 5]],
        ['tree: parent not in the tree', 'tree', ['id' => 3, 'parent' => 99]],
        ['tree: row not in the tree', 'tree', ['id' => 99, 'parent' => null]],
        ['tree: ids "003" under "001"', 'tree', ['id' => '003', 'parent' => '001']],
    ];

    $answers = [];
    foreach ($cases as [$label, $grid, $payload]) {
        $uri = $grid === 'sorted' ? '/admin/parity-sorted/_brume/reorder' : '/admin/parity-tree/_brume/reorder';
        $response = $this->postJson($uri, $payload);
        $answers[] = [
            'label' => $label,
            'grid' => $grid,
            'payload' => $payload,
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getContent()),
            'stored' => goParityOrderingStored($grid),
        ];
    }

    goParityOrderingWrite('validate-reorder', $answers);
    expect(array_column($answers, 'status'))->each->toBeIn([200, 409, 422]);
});
