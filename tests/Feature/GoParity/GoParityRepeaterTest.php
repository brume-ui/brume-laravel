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

// Golden envelopes and validation answers for brume-go's G5a parity test (brume-go
// dbtest/parity_repeaters_test.go): one Resource declaring a table repeater with a when() branch,
// a stacked repeater with a nested repeater, an embeds block and a tree over one fixed row, time
// frozen, each variant written to tests/fixtures/go-parity/<variant>.json. Regenerate by running
// this file; brume-go copies the JSON into testdata/laravel/.

class GoParityRepeater extends Model
{
    protected $table = 'parity_repeaters';

    protected $guarded = [];

    protected $casts = [
        'size_chart' => 'array',
        'faqs' => 'array',
        'meta' => 'array',
        'related_categories' => 'array',
    ];
}

class GoParityRepeaterResource extends Resource
{
    protected string $model = GoParityRepeater::class;

    protected string $name = '結構';

    /** The workbench's ShowcaseItem::CATEGORY_TREE. */
    public const CATEGORY_TREE = [
        ['id' => 1, 'name' => '廚房用品', 'parent_id' => 0],
        ['id' => 2, 'name' => '餐具', 'parent_id' => 1],
        ['id' => 3, 'name' => '杯盤', 'parent_id' => 2],
        ['id' => 4, 'name' => '刀叉匙', 'parent_id' => 2],
        ['id' => 5, 'name' => '烹調器具', 'parent_id' => 1],
        ['id' => 6, 'name' => '居家布品', 'parent_id' => 0],
        ['id' => 7, 'name' => '桌巾與餐墊', 'parent_id' => 6],
        ['id' => 8, 'name' => '抱枕與毯子', 'parent_id' => 6],
        ['id' => 9, 'name' => '文具', 'parent_id' => 0],
        ['id' => 10, 'name' => '燈具', 'parent_id' => 0],
    ];

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('name', '名稱')->required();
        // The workbench 欄位示範 size chart, plus distinct sizes.
        $form->table('size_chart', '尺寸表', function (Form $form) {
            $form->text('size', '尺寸')->required()->maxLength(10);
            $form->number('chest', '胸圍')->min(0);
            $form->number('length', '衣長')->min(0);
            $form->number('shoulder', '肩寬')->min(0);
            $form->select('fit', '版型')->options(['regular' => '標準', 'loose' => '寬鬆'])->default('regular')
                ->when('loose', fn (Form $form) => $form->text('ease', '寬鬆說明')->required()->maxLength(30));
        })->max(8)->distinct('size');
        $form->repeater('faqs', '常見問題', function (Form $form) {
            $form->text('question', '問題')->required()->maxLength(120);
            $form->repeater('links', '連結', function (Form $form) {
                $form->text('url', '網址');
            })->max(2);
        });
        // The workbench 欄位示範 meta block.
        $form->embeds('meta', '附加資訊', function (Form $form) {
            $form->select('color', '顏色')->options(['teal' => '青', 'sand' => '沙', 'slate' => '灰', 'rose' => '玫瑰'])->default('teal');
            $form->textarea('note', '附註')->maxLength(500);
            $form->color('accent', '強調色')->alpha();
        });
        $form->tree('related_categories', '相關分類')->nodes(self::CATEGORY_TREE)->expand(false);
    }
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');

    Schema::create('parity_repeaters', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->json('size_chart')->nullable();
        $table->json('faqs')->nullable();
        $table->json('meta')->nullable();
        $table->json('related_categories')->nullable();
        $table->timestamps();
    });
    // Two keyed size_chart rows (the first with a key no field declares), one legacy faqs row
    // (no _brume, its nested link neither), meta with a key no field declares.
    DB::table('parity_repeaters')->insert([
        'name' => 'Alpha',
        'size_chart' => json_encode([
            ['_brume' => ['key' => 'row-s'], 'size' => 'S', 'chest' => 92, 'length' => 64, 'shoulder' => 40, 'fit' => 'regular', 'legacy_note' => '舊尺寸'],
            ['_brume' => ['key' => 'row-m'], 'size' => 'M', 'chest' => 98, 'length' => 67, 'shoulder' => 42, 'fit' => 'loose', 'ease' => '下擺略寬'],
        ]),
        'faqs' => json_encode([
            ['question' => '可以退貨嗎？', 'links' => [['url' => 'https://example.com/returns']]],
        ]),
        'meta' => json_encode(['color' => 'sand', 'extra' => 1]),
        'related_categories' => json_encode(['3', '4']),
        'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
    ]);

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeResource('parity-repeaters', GoParityRepeaterResource::class)->names('brume.parity-repeaters');
        });
    Route::getRoutes()->refreshNameLookups();
});

function goParityRepeaterWrite(string $variant, mixed $data): void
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

it('writes the Go repeater parity envelope', function (string $variant, string $uri) {
    $this->actingAs(brumeUser(), 'brume');

    $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
    goParityRepeaterWrite($variant, $envelope);
})->with([
    'form-repeaters-create' => ['form-repeaters-create', '/admin/parity-repeaters/create'],
    'form-repeaters-edit' => ['form-repeaters-edit', '/admin/parity-repeaters/1/edit'],
]);

// Each case PUTs row 1's complete form values (as the edit dialog serves them, the legacy faqs row
// with its derived key) with the case's change applied to a deep copy, in order. It records the
// status, the errors and row 1 afterwards (the JSON columns decoded). Cases that pass are written,
// so later cases start from what they stored.
it('writes the Go repeater validation answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $base = json_decode($this->getJson('/admin/parity-repeaters/1/edit', ['X-Brume-Form' => '1'])->assertOk()->getContent())->page->values;

    $cases = [
        'complete' => fn ($p) => null,
        'reorder rows' => function ($p) {
            $p->size_chart = array_reverse($p->size_chart);
        },
        'forged hidden ease on a regular row' => function ($p) {
            $p->size_chart[0]->ease = '偽造';
        },
        'loose row without ease' => function ($p) {
            $p->size_chart[0]->fit = 'loose';
            unset($p->size_chart[0]->ease);
        },
        'duplicate size' => function ($p) {
            $p->size_chart[1]->size = 'S';
        },
        'key of 513 bytes' => function ($p) {
            $p->size_chart[0]->_brume = (object) ['key' => str_repeat('k', 513)];
        },
        '_brume with id' => function ($p) {
            $p->size_chart[0]->_brume = (object) ['key' => 'row-s', 'id' => '1'];
        },
        'scalar row' => function ($p) {
            $p->size_chart[1] = 'x';
        },
        'over max rows' => function ($p) {
            $p->size_chart = array_map(fn (int $i) => (object) [
                '_brume' => (object) ['key' => "row-new-{$i}"], 'size' => "N{$i}", 'fit' => 'regular',
            ], range(1, 9));
        },
        'nested rows over max' => function ($p) {
            $p->faqs[0]->links = array_map(fn (int $i) => (object) [
                '_brume' => (object) ['key' => "link-new-{$i}"], 'url' => "https://example.com/{$i}",
            ], range(1, 3));
        },
        'nested row question missing' => function ($p) {
            $p->faqs[0]->question = '';
        },
        'tree parent expands to its leaves' => function ($p) {
            $p->related_categories = ['2'];
        },
        'tree unknown id' => function ($p) {
            $p->related_categories = ['99'];
        },
        'embeds color outside the options' => function ($p) {
            $p->meta->color = 'purple';
        },
        'remove a row' => function ($p) {
            $p->size_chart = [$p->size_chart[1]];
        },
    ];

    $answers = [];
    foreach ($cases as $label => $change) {
        $payload = json_decode(json_encode($base));
        $change($payload);
        $response = $this->call('PUT', '/admin/parity-repeaters/1', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['values' => $payload]));
        $row = DB::table('parity_repeaters')->where('id', 1)->first();
        $answers[] = [
            'label' => $label,
            'payload' => $payload,
            'status' => $response->getStatusCode(),
            'errors' => $response->getStatusCode() === 422 ? json_decode($response->getContent())->errors : null,
            'stored' => [
                'name' => $row->name,
                'size_chart' => json_decode($row->size_chart),
                'faqs' => json_decode($row->faqs),
                'meta' => json_decode($row->meta),
                'related_categories' => json_decode($row->related_categories),
            ],
        ];
    }
    goParityRepeaterWrite('validate-repeaters', $answers);
    expect(array_column($answers, 'status'))->each->toBeIn([200, 422]);
});
