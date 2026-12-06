<?php

use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Metrics\BarCard;
use Brume\Metrics\DonutCard;
use Brume\Metrics\LineCard;
use Brume\Metrics\RadialCard;
use Brume\Metrics\StatCard;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Card;
use Brume\Widgets\Fragment;
use Brume\Widgets\Modal;
use Brume\Widgets\Tabs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

const METRIC_RANGES = ['7' => '近 7 天', '30' => '近 30 天'];

/** The page schema of $nodes on a page titled 報表, for a request to $uri. */
function metricPage(string $uri, mixed ...$nodes): array
{
    $schema = Page::make('報表')->body(...$nodes)->toSchema(Request::create($uri));
    expect(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $schema], 'PageEnvelope'))->toBe([]);

    return $schema;
}

/** The nodes of the one full-width column of metricPage(). */
function metricNodes(string $uri, mixed ...$nodes): array
{
    return metricPage($uri, ...$nodes)['body'][0]['columns'][0]['children'];
}

function metricNode(mixed $card, string $uri = '/'): array
{
    return metricNodes($uri, $card)[0];
}

/** A ranged StatCard keyed revenue whose closure records every range it is called with. */
function rangedRevenue(array &$calls): StatCard
{
    return StatCard::make('revenue', '營收')
        ->ranges(METRIC_RANGES, 7)
        ->data(function (?string $range) use (&$calls) {
            $calls[] = $range;

            return StatCard::values((int) $range * 100);
        });
}

class NewMembersCard extends StatCard
{
    protected string $key = 'new-members';

    protected string $title = '新會員';

    protected array $ranges = ['7' => '近 7 天', '30' => '近 30 天'];

    protected ?string $defaultRange = '7';

    protected function resolve(?string $range): mixed
    {
        return StatCard::values(value: (int) $range * 2, delta: 0.124, trend: [1, 2, 3]);
    }
}

it('emits a stat node from a data closure', function () {
    $node = metricNode(StatCard::make('orders', '訂單數')
        ->description('本月')
        ->hint('含已取消')
        ->format(['style' => 'decimal'])
        ->data(fn (?string $range) => StatCard::values(value: 42, delta: 0.124, trend: [1, 2.5, '3'])));

    expect($node)->toBe([
        'type' => 'metric',
        'kind' => 'stat',
        'key' => 'orders',
        'title' => '訂單數',
        'description' => '本月',
        'hint' => '含已取消',
        'props' => [
            'value' => 42,
            'format' => ['style' => 'decimal'],
            'delta' => ['value' => 0.124],
            'trend' => [1, 2.5, '3'],
        ],
    ]);
});

it('emits a static stat card declared without a closure', function () {
    $node = metricNode(StatCard::make('stock', '庫存')->value('1234.50')->delta(-0.05, '上月', 'down')->trend([3, 2, 1]));

    expect($node)->toBe([
        'type' => 'metric',
        'kind' => 'stat',
        'key' => 'stock',
        'title' => '庫存',
        'props' => [
            'value' => '1234.50',
            'delta' => ['value' => -0.05, 'period' => '上月', 'good' => 'down'],
            'trend' => [3, 2, 1],
        ],
    ]);
});

it('takes a full delta object from the data closure', function () {
    $node = metricNode(StatCard::make('orders', '訂單數')->data(fn () => [
        'value' => 10,
        'delta' => ['value' => 0.5, 'period' => '上月', 'good' => 'none', 'format' => ['style' => 'percent']],
    ]));

    expect($node['props'])->toBe(['value' => 10, 'delta' => ['value' => 0.5, 'format' => ['style' => 'percent'], 'period' => '上月', 'good' => 'none']]);
});

it('emits a line node with its settings and the closure rows', function () {
    $rows = [['week' => '2026-11-02', 'revenue' => 1200], ['week' => '2026-11-09', 'revenue' => '980.5']];
    $node = metricNode(LineCard::make('weekly', '每週營收')
        ->xKey('week')->xType('time')->xFormat(['month' => 'short'])
        ->series([['key' => 'revenue', 'label' => '營收', 'color' => 2]])
        ->area()->curve('linear')->includeZero()
        ->valueFormat(['style' => 'currency', 'currency' => 'TWD'])->axisFormat(['notation' => 'compact'])
        ->height(420)->emptyMessage('沒有資料')
        ->data(fn () => $rows));

    expect($node)->toBe([
        'type' => 'metric',
        'kind' => 'line',
        'key' => 'weekly',
        'title' => '每週營收',
        'props' => [
            'data' => $rows,
            'xKey' => 'week',
            'xType' => 'time',
            'xFormat' => ['month' => 'short'],
            'series' => [['key' => 'revenue', 'label' => '營收', 'color' => 2]],
            'area' => true,
            'curve' => 'linear',
            'includeZero' => true,
            'valueFormat' => ['style' => 'currency', 'currency' => 'TWD'],
            'axisFormat' => ['notation' => 'compact'],
            'height' => 420,
            'emptyMessage' => '沒有資料',
        ],
    ]);
});

it('emits a bar node', function () {
    $node = metricNode(BarCard::make('categories', '分類營收')
        ->categoryKey('category')
        ->series([['key' => 'revenue', 'label' => '營收']])
        ->orientation('horizontal')->layout('stacked')->valueFormat(['style' => 'decimal'])->height(300)
        ->data(fn () => [['category' => '書籍', 'revenue' => 10], ['category' => '文具', 'revenue' => null]]));

    expect($node['kind'])->toBe('bar')
        ->and($node['props'])->toBe([
            'data' => [['category' => '書籍', 'revenue' => 10], ['category' => '文具', 'revenue' => null]],
            'categoryKey' => 'category',
            'series' => [['key' => 'revenue', 'label' => '營收']],
            'orientation' => 'horizontal',
            'layout' => 'stacked',
            'valueFormat' => ['style' => 'decimal'],
            'height' => 300,
        ]);
});

it('emits a donut node', function () {
    $node = metricNode(DonutCard::make('status', '訂單狀態')
        ->centerLabel('筆訂單')->maxSlices(5)->valueFormat(['style' => 'decimal'])->size(180)
        ->data(fn () => [['label' => '已付款', 'value' => 3, 'key' => 'paid', 'color' => 1], ['label' => '待付款', 'value' => '2']]));

    expect($node['kind'])->toBe('donut')
        ->and($node['props'])->toBe([
            'data' => [['label' => '已付款', 'value' => 3, 'key' => 'paid', 'color' => 1], ['label' => '待付款', 'value' => '2']],
            'centerLabel' => '筆訂單',
            'maxSlices' => 5,
            'valueFormat' => ['style' => 'decimal'],
            'size' => 180,
        ]);
});

it('emits a radial node with one or several rings and a height', function () {
    $one = metricNode(RadialCard::make('goal', '目標')->height(160)->data(fn () => [['label' => '達成率', 'value' => 72]]));
    $many = metricNode(RadialCard::make('goals', '目標')->valueFormat(['style' => 'percent'])
        ->data(fn () => [['label' => 'A', 'value' => 3, 'max' => 4], ['label' => 'B', 'value' => '1.5', 'max' => '2']]));

    expect($one['kind'])->toBe('radial')
        ->and($one['props'])->toBe(['rings' => [['label' => '達成率', 'value' => 72]], 'height' => 160])
        ->and($many['props'])->toBe([
            'rings' => [['label' => 'A', 'value' => 3, 'max' => 4], ['label' => 'B', 'value' => '1.5', 'max' => '2']],
            'valueFormat' => ['style' => 'percent'],
        ]);
});

it('normalises range values to strings, keeps markup in labels verbatim and selects the int default', function () {
    $calls = [];
    $node = metricNode(StatCard::make('revenue', '營收')
        ->ranges(['7' => '近 7 天', '30' => '<script>alert(1)</script>'], 7)
        ->data(function (?string $range) use (&$calls) {
            $calls[] = $range;

            return StatCard::values(1);
        }));

    expect($node)->toBe([
        'type' => 'metric',
        'kind' => 'stat',
        'key' => 'revenue',
        'title' => '營收',
        'ranges' => [['value' => '7', 'label' => '近 7 天'], ['value' => '30', 'label' => '<script>alert(1)</script>']],
        'range' => '7',
        'defaultRange' => '7',
        'props' => ['value' => 1],
    ])->and($calls)->toBe(['7']);
});

it('selects the range named by metric[<key>] and passes it to the closure as a string', function () {
    $calls = [];
    $node = metricNode(rangedRevenue($calls), '/?metric[revenue]=30');

    expect($node['range'])->toBe('30')
        ->and($node['defaultRange'])->toBe('7')
        ->and($node['props'])->toBe(['value' => 3000])
        ->and($calls)->toBe(['30']);
});

it('falls back to the default range on a malformed or unknown metric query', function (string $query) {
    $calls = [];
    $node = metricNode(rangedRevenue($calls), '/?'.$query);

    expect($node['range'])->toBe('7')->and($calls)->toBe(['7']);
})->with([
    'metric=7',
    'metric[revenue][]=30',
    'metric[revenue]=999',
    'metric[unknown]=7',
    'metric[REVENUE]=30',
    'metric[revenue]=',
    'metric[revenue][a]=30',
]);

it('renders the page over HTTP with defaults for a malformed metric query', function (string $query) {
    $this->actingAs(brumeUser(), 'brume');
    $calls = [];
    Route::middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->get('/report', fn () => Page::make('報表')->body(rangedRevenue($calls)));

    $this->get('/report?'.$query)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('brume/page')
        ->where('envelope.page.body.0.columns.0.children.0.range', '7')
        ->where('envelope.page.body.0.columns.0.children.0.props.value', 700));
})->with(['metric=7', 'metric[revenue][]=30', 'metric[revenue]=999', 'metric[unknown]=7', 'metric[REVENUE]=7']);

it('reads the range over HTTP', function () {
    $this->actingAs(brumeUser(), 'brume');
    $calls = [];
    Route::middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->get('/report', fn () => Page::make('報表')->body(rangedRevenue($calls)));

    $response = $this->get('/report?metric[revenue]=30')->assertOk();
    $envelope = $response->viewData('page')['props']['envelope'];

    expect($envelope['page']['body'][0]['columns'][0]['children'][0])->toMatchArray(['range' => '30', 'props' => ['value' => 3000]])
        ->and(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
});

it('emits the same node from a class-based card as from the closure form', function () {
    $closure = StatCard::make('new-members', '新會員')
        ->ranges(['7' => '近 7 天', '30' => '近 30 天'], '7')
        ->data(fn (?string $range) => StatCard::values(value: (int) $range * 2, delta: 0.124, trend: [1, 2, 3]));

    expect(metricNode(NewMembersCard::make(), '/?metric[new-members]=30'))
        ->toBe(metricNode($closure, '/?metric[new-members]=30'))
        ->and(metricNode(NewMembersCard::make())['props']['value'])->toBe(14);
});

it('places metric cards in rows, cards and tabs', function () {
    $schema = metricPage('/',
        Card::make('KPI', StatCard::make('a', 'A')->value(1)),
        Tabs::make('t')->tab('one', 'One', StatCard::make('b', 'B')->value(2))->tab('two', 'Two', StatCard::make('c', 'C')->value(3)),
    );

    expect($schema['body'][0]['columns'][0]['children'][0]['children'][0]['key'])->toBe('a')
        ->and($schema['body'][0]['columns'][0]['children'][1]['tabs'][1]['children'][0]['key'])->toBe('c');
});

it('refuses a duplicate key, also across two tabs, naming the page and the key', function () {
    $twice = fn () => metricPage('/', StatCard::make('revenue', 'A')->value(1), StatCard::make('revenue', 'B')->value(2));
    $tabs = fn () => metricPage('/', Tabs::make('t')
        ->tab('one', 'One', StatCard::make('revenue', 'A')->value(1))
        ->tab('two', 'Two', Card::make('c', StatCard::make('revenue', 'B')->value(2))));

    foreach ([$twice, $tabs] as $build) {
        expect(thrownMessage($build, LogicException::class))->toContain('報表')->toContain('revenue')->toContain('重複');
    }
});

it('refuses a bad declaration, naming the page and the key', function (Closure $card, string $problem) {
    expect(thrownMessage(fn () => metricPage('/', $card()), LogicException::class))
        ->toContain('報表')->toContain($problem);
})->with([
    'upper-case key' => [fn () => StatCard::make('REVENUE', '營收')->value(1), 'REVENUE'],
    'key with a space' => [fn () => StatCard::make('my key', '營收')->value(1), 'my key'],
    'default not among the options' => [fn () => StatCard::make('revenue', '營收')->ranges(METRIC_RANGES, '90')->data(fn () => StatCard::values(1)), 'revenue'],
    'one option' => [fn () => StatCard::make('revenue', '營收')->ranges(['7' => '近 7 天'], '7')->data(fn () => StatCard::values(1)), 'revenue'],
    'no data' => [fn () => StatCard::make('revenue', '營收'), 'revenue'],
    'ranges on a static card' => [fn () => StatCard::make('revenue', '營收')->ranges(METRIC_RANGES, '7')->value(1), 'revenue'],
    'line without series' => [fn () => LineCard::make('revenue', '營收')->xKey('x')->data(fn () => []), 'revenue'],
    'line without xKey' => [fn () => LineCard::make('revenue', '營收')->series([['key' => 'v', 'label' => 'V']])->data(fn () => []), 'revenue'],
    'bar without categoryKey' => [fn () => BarCard::make('revenue', '營收')->series([['key' => 'v', 'label' => 'V']])->data(fn () => []), 'revenue'],
]);

it('refuses a class-based card without a key', function () {
    $card = new class extends StatCard {};

    expect(thrownMessage(fn () => metricPage('/', $card::make()->value(1)), LogicException::class))->toContain('報表')->toContain('key');
});

it('refuses a ranged card in lazy content or a modal, and allows a static one there', function () {
    $request = Request::create('/admin/fragments/x', 'GET', server: ['HTTP_X_BRUME_FRAGMENT' => '1']);
    $calls = [];

    expect(thrownMessage(fn () => Fragment::make(rangedRevenue($calls))->toResponse($request), LogicException::class))
        ->toContain('revenue')->toContain('延遲載入')
        ->and(thrownMessage(fn () => metricPage('/', Card::make('c')->tools(Modal::make('o', 'T')->body(rangedRevenue($calls)))), LogicException::class))
        ->toContain('報表')->toContain('revenue')
        ->and($calls)->toBe([]);

    $response = Fragment::make(StatCard::make('stock', '庫存')->value(3))->toResponse($request);
    expect(JsonSchema::errors($response->getData(true), 'FragmentResponse'))->toBe([])
        ->and($response->getData(true)['nodes'][0])->toMatchArray(['type' => 'metric', 'key' => 'stock', 'props' => ['value' => 3]]);
});

it('renders a card whose data fails in the error state, reports it and keeps the other cards', function (Closure $card) {
    Exceptions::fake();

    $nodes = metricNodes('/', StatCard::make('ok', 'OK')->value(1), $card(), StatCard::make('ok-too', 'OK')->data(fn () => StatCard::values(2)));

    expect($nodes[1])->toHaveKey('error', true)->not->toHaveKey('props')
        ->and($nodes[0]['props'])->toBe(['value' => 1])
        ->and($nodes[2]['props'])->toBe(['value' => 2]);
    Exceptions::assertReportedCount(1);
})->with([
    'throws' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => throw new RuntimeException('database down'))],
    'stat without value' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => ['delta' => 1])],
    'stat non-numeric string' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => StatCard::values('lots'))],
    'stat NAN' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => StatCard::values(NAN))],
    'stat INF delta' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => StatCard::values(1, INF))],
    'stat NAN in trend' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => StatCard::values(1, null, [1, NAN]))],
    'stat not an array' => [fn () => StatCard::make('bad', 'Bad')->data(fn () => 5)],
    'static NAN' => [fn () => StatCard::make('bad', 'Bad')->value(NAN)],
    'line not a list' => [fn () => LineCard::make('bad', 'Bad')->xKey('x')->series([['key' => 'v', 'label' => 'V']])->data(fn () => ['x' => 1])],
    'line NAN value' => [fn () => LineCard::make('bad', 'Bad')->xKey('x')->series([['key' => 'v', 'label' => 'V']])->data(fn () => [['x' => 'a', 'v' => NAN]])],
    'line text value' => [fn () => LineCard::make('bad', 'Bad')->xKey('x')->series([['key' => 'v', 'label' => 'V']])->data(fn () => [['x' => 'a', 'v' => 'many']])],
    'line invalid UTF-8' => [fn () => LineCard::make('bad', 'Bad')->xKey('x')->series([['key' => 'v', 'label' => 'V']])->data(fn () => [['x' => "\xB1\x31", 'v' => 1]])],
    'bar row not an array' => [fn () => BarCard::make('bad', 'Bad')->categoryKey('c')->series([['key' => 'v', 'label' => 'V']])->data(fn () => [1, 2])],
    'donut slice without label' => [fn () => DonutCard::make('bad', 'Bad')->data(fn () => [['value' => 1]])],
    'donut INF' => [fn () => DonutCard::make('bad', 'Bad')->data(fn () => [['label' => 'a', 'value' => INF]])],
    'radial no rings' => [fn () => RadialCard::make('bad', 'Bad')->data(fn () => [])],
    'radial five rings' => [fn () => RadialCard::make('bad', 'Bad')->data(fn () => array_fill(0, 5, ['label' => 'a', 'value' => 1]))],
    'radial bad max' => [fn () => RadialCard::make('bad', 'Bad')->data(fn () => [['label' => 'a', 'value' => 1, 'max' => 'x']])],
]);

it('reports once per failing card and shows no exception text, even with APP_DEBUG', function () {
    config(['app.debug' => true]);
    Exceptions::fake();
    $calls = [];

    $nodes = metricNodes('/?metric[revenue]=30',
        StatCard::make('revenue', '營收')->ranges(METRIC_RANGES, '7')->data(fn () => throw new RuntimeException('secret detail')),
        rangedRevenueKeyed('orders', $calls),
        DonutCard::make('status', '狀態')->data(fn () => [['label' => 'a', 'value' => NAN]]),
    );

    expect($nodes[0])->toBe([
        'type' => 'metric',
        'kind' => 'stat',
        'key' => 'revenue',
        'title' => '營收',
        'ranges' => [['value' => '7', 'label' => '近 7 天'], ['value' => '30', 'label' => '近 30 天']],
        'range' => '30',
        'defaultRange' => '7',
        'error' => true,
    ])
        ->and(json_encode($nodes))->not->toContain('secret')
        ->and($nodes[1]['props'])->toBe(['value' => 700])
        ->and($nodes[2])->toHaveKey('error', true);
    Exceptions::assertReportedCount(2);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'secret detail');
});

it('does not run metric closures on a Grid endpoint capture walk', function () {
    $calls = [];
    $page = Page::make('報表')->row(fn (Row $row) => $row->column(12, rangedRevenue($calls)));

    expect($page->embeddedGrid(Request::create('/')))->toBeNull()
        ->and($calls)->toBe([]);
});

function rangedRevenueKeyed(string $key, array &$calls): StatCard
{
    return StatCard::make($key, $key)
        ->ranges(METRIC_RANGES, '7')
        ->data(function (?string $range) use (&$calls) {
            $calls[] = $range;

            return StatCard::values((int) $range * 100);
        });
}
