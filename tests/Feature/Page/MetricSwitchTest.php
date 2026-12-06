<?php

use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Metrics\LineCard;
use Brume\Metrics\StatCard;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Support\Assets;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Brume\Widgets\Card;
use Brume\Widgets\Tabs;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/** The headers the client sends with a range switch (fetchJson adds Accept and X-Requested-With). */
function switchHeaders(string $key): array
{
    return ['X-Brume-Metric' => $key, 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];
}

/** Routes under /admin behind Brume's middleware and brume.auth, as a project's routes/brume.php is loaded. */
function switchRoutes(Closure $routes): void
{
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group($routes);
    Route::getRoutes()->refreshNameLookups();
}

/** A ranged StatCard whose closure records every range it is called with under $calls[$key]. */
function countedCard(string $key, ArrayObject $calls): StatCard
{
    return StatCard::make($key, $key)
        ->ranges(['7' => '近 7 天', '30' => '近 30 天', '365' => '近一年'], 7)
        ->data(function (?string $range) use ($key, $calls) {
            $calls[$key] = [...$calls[$key] ?? [], $range];

            return StatCard::values((int) $range * 100);
        });
}

/** Two ranged cards (one in a second tab), a static card and an embedded Grid over cell_items. */
function switchPage(ArrayObject $calls): Page
{
    $grid = Grid::make(CellItem::query())->title('Items')->perPage(2);
    $grid->column('customer', '客戶');

    return Page::make('報表')
        ->row(fn (Row $row) => $row
            ->column(4, countedCard('revenue', $calls))
            ->column(4, StatCard::make('stock', '庫存')->data(function () use ($calls) {
                $calls['stock'] = [...$calls['stock'] ?? [], null];

                return StatCard::values(5);
            }))
            ->column(4, Card::make('趨勢', Tabs::make('t')
                ->tab('first', '第一', countedCard('orders', $calls))
                ->tab('second', '第二', LineCard::make('trend', '趨勢')
                    ->xKey('x')->series([['key' => 'y', 'label' => 'Y']])
                    ->ranges(['7' => '7', '30' => '30'], '7')
                    ->data(function (?string $range) use ($calls) {
                        $calls['trend'] = [...$calls['trend'] ?? [], $range];

                        return [['x' => 'a', 'y' => 1]];
                    })))))
        ->body($grid);
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    // An object, not an array: Pest keeps dynamic test properties out of reach of a reference.
    $calls = $this->calls = new ArrayObject;
    switchRoutes(function () use ($calls) {
        Route::brumePage('report', fn () => switchPage($calls));
        Route::get('form', fn () => Form::make()->title('F'));
        Route::get('away', fn () => redirect('/admin/report'));
        Route::get('boom', fn () => Page::make('報表')->body(StatCard::make('revenue', '營收')
            ->ranges(['7' => '7', '30' => '30'], '7')
            ->data(fn (?string $range) => throw new RuntimeException('secret detail'))));
        Route::get('bad-shape/{shape}', fn (string $shape) => Page::make('報表')->body(StatCard::make('revenue', '營收')
            ->ranges(['7' => '7', '30' => '30'], '7')
            ->data(fn (?string $range) => match ($shape) {
                'nan' => ['value' => NAN],
                'inf' => ['value' => INF],
                'string' => ['value' => 'many'],
                'missing' => ['trend' => [1, 2]],
            })));
        // The same key in two Tabs: a declaration error the switch's capture walk runs into.
        Route::get('duplicate', fn () => Page::make('報表')->body(Tabs::make('tabs')
            ->tab('first', '一', countedCard('revenue', $calls))
            ->tab('second', '二', countedCard('revenue', $calls))));
        Route::get('guarded', fn () => switchPage($calls))->middleware('can:see-report');
    });
});

it('answers a switch with the one card at the asked range, resolving only its closure and querying no grid', function () {
    CellItem::create(['shop_id' => 1, 'customer' => 'A']);
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        if (str_contains($query->sql, 'cell_items')) {
            $queries++;
        }
    });

    $response = $this->get('/admin/report?metric[revenue]=30&filter[status]=paid&page=2', switchHeaders('revenue'))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/json');

    expect($response->json())->toBe([
        'schemaVersion' => '0.4.0',
        'node' => [
            'type' => 'metric',
            'kind' => 'stat',
            'key' => 'revenue',
            'title' => 'revenue',
            'ranges' => [
                ['value' => '7', 'label' => '近 7 天'],
                ['value' => '30', 'label' => '近 30 天'],
                ['value' => '365', 'label' => '近一年'],
            ],
            'range' => '30',
            'defaultRange' => '7',
            'props' => ['value' => 3000],
        ],
    ])
        ->and(JsonSchema::errors($response->json(), 'MetricResponse'))->toBe([])
        ->and($this->calls->getArrayCopy())->toBe(['revenue' => ['30']])
        ->and($queries)->toBe(0)
        ->and($response->headers->get('Vary'))->toContain('X-Brume-Metric');
});

it('answers the default range when the switch carries no metric parameter (switching back to the default)', function () {
    $this->get('/admin/report', switchHeaders('revenue'))
        ->assertOk()
        ->assertJsonPath('node.range', '7')
        ->assertJsonPath('node.props.value', 700);

    expect($this->calls->getArrayCopy())->toBe(['revenue' => ['7']]);
});

it('switches a card in a tab that is not the first one', function () {
    $this->get('/admin/report?metric[trend]=30', switchHeaders('trend'))
        ->assertOk()
        ->assertJsonPath('node.kind', 'line')
        ->assertJsonPath('node.range', '30');

    expect($this->calls->getArrayCopy())->toBe(['trend' => ['30']]);
});

it('answers an unknown key or a card without ranges with a JSON 404', function (string $key) {
    $this->get('/admin/report?metric['.$key.']=7', switchHeaders($key))
        ->assertNotFound()
        ->assertJsonStructure(['message']);

    expect($this->calls->getArrayCopy())->toBe([]);
})->with(['unknown', 'stock', 'REVENUE']);

it('answers a range that is not among the options with a JSON 422', function (string $query) {
    $this->get('/admin/report?'.$query, switchHeaders('revenue'))
        ->assertUnprocessable()
        ->assertJsonStructure(['message']);

    expect($this->calls->getArrayCopy())->toBe([]);
})->with(['metric[revenue]=999']);

it('answers the default range for a malformed metric query the page URL may carry', function (string $query) {
    $this->get('/admin/report?'.$query, switchHeaders('revenue'))
        ->assertOk()
        ->assertJsonPath('node.range', '7')
        ->assertJsonPath('node.props.value', 700);

    expect($this->calls->getArrayCopy())->toBe(['revenue' => ['7']]);
})->with(['metric=7', 'metric[revenue][]=30', 'metric[revenue]=', 'metric[other]=30']);

it('answers a closure that throws with a 500, reports it and leaks no detail', function () {
    Exceptions::fake();
    config(['app.debug' => true]);

    $response = $this->get('/admin/boom?metric[revenue]=30', switchHeaders('revenue'))->assertStatus(500);

    expect($response->json('message'))->toBeString()->not->toContain('secret detail');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'secret detail');
});

it('answers data of the wrong shape with a 500 and reports it once', function (string $shape) {
    Exceptions::fake();

    $response = $this->get("/admin/bad-shape/{$shape}?metric[revenue]=30", switchHeaders('revenue'))->assertStatus(500);

    expect($response->json('message'))->toBe(__('brume::metric.failed'))
        ->and($response->headers->get('Vary'))->toContain('X-Brume-Metric');
    Exceptions::assertReportedCount(1);
})->with(['nan', 'inf', 'string', 'missing']);

it('answers a declaration error met on the switch side (a key in two Tabs) like a failed card: a JSON 500, reported', function () {
    Exceptions::fake();
    config(['app.debug' => true]);

    $response = $this->get('/admin/duplicate?metric[revenue]=30', switchHeaders('revenue'))->assertStatus(500);

    expect($response->json('message'))->toBe(__('brume::metric.failed'))
        ->and($response->headers->get('Content-Type'))->toContain('application/json')
        ->and($response->headers->get('Vary'))->toContain('X-Brume-Metric');
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (InvalidArgumentException $e) => str_contains($e->getMessage(), '「revenue」')
        && str_contains($e->getMessage(), '頁面「報表」'));
    // The page itself still fails loudly for its developer.
    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/admin/duplicate'))->toThrow(InvalidArgumentException::class, '「revenue」');
});

it('answers an expired session like a form XHR: a JSON 401', function () {
    Auth::guard('brume')->logout();

    $this->get('/admin/report?metric[revenue]=30', ['X-Brume-Form' => '1'])->assertUnauthorized();
    $this->get('/admin/report?metric[revenue]=30', switchHeaders('revenue'))
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);
    // The header alone is enough, as X-Brume-Form's is.
    $this->get('/admin/report?metric[revenue]=30', ['X-Brume-Metric' => 'revenue'])
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);

    expect($this->calls->getArrayCopy())->toBe([]);
});

it('keeps the route gate in front of a switch', function () {
    Gate::define('see-report', fn () => false);

    $this->get('/admin/guarded?metric[revenue]=30', switchHeaders('revenue'))->assertForbidden();

    expect($this->calls->getArrayCopy())->toBe([]);
});

it('leaves a redirect or a form unchanged under the header', function (string $uri) {
    $plain = $this->get($uri);
    $switched = $this->get($uri, ['X-Brume-Metric' => 'revenue']);

    expect($switched->getStatusCode())->toBe($plain->getStatusCode())
        ->and($switched->headers->get('Location'))->toBe($plain->headers->get('Location'))
        ->and($switched->headers->get('Content-Type'))->toBe($plain->headers->get('Content-Type'));
})->with(['/admin/away', '/admin/form']);

it('marks every page response with Vary: X-Brume-Metric', function () {
    $response = $this->get('/admin/report')->assertOk();
    expect($response->headers->get('Vary'))->toContain('X-Brume-Metric');

    $inertia = $this->get('/admin/report', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Assets::version()])->assertOk();
    expect($inertia->headers->get('Vary'))->toContain('X-Brume-Metric');
});

it('keeps metric[...] when the embedded grid redirects an out-of-range page', function () {
    CellItem::create(['shop_id' => 1, 'customer' => 'A']);

    $location = $this->get('/admin/report?metric[revenue]=30&page=9')->assertRedirect()->headers->get('Location');

    expect(urldecode($location))->toContain('metric[revenue]=30')->toContain('page=1');
});
