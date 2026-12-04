<?php

use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\User;
use Brume\Page\Page;
use Brume\Tests\Support\JsonSchema;
use Brume\Widgets\Alert;
use Brume\Widgets\Card;
use Brume\Widgets\DialogTable;
use Brume\Widgets\Fragment;
use Brume\Widgets\Markdown;
use Brume\Widgets\Modal;
use Brume\Widgets\Table;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

const FRAGMENT = ['X-Brume-Fragment' => '1'];

function historyTable(int $page): Table
{
    $rows = [
        1 => [['A-1', Table::badge('paid', 'success')], ['A-2', Table::link('open', '/orders/2')]],
        2 => [['A-3', Table::badge('late', 'danger')]],
    ];

    return Table::make(['number' => 'Number', 'state' => 'State'], $rows[$page] ?? [])->empty('Nothing')->page($page, $page < 2);
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])->group(function () {
        Route::get('fragments/details', fn () => Fragment::make(Alert::make('Loaded lazily')->warning(), Markdown::make('**md**')));
        Route::get('fragments/history', fn () => historyTable(Fragment::requestedPage()));
        Route::get('fragments/alert', fn () => Alert::make('single widget'));
        Route::get('fragments/plain', fn () => Table::make(['a' => 'A'], [['x']]));
        Route::get('fragments/bad-grid', fn () => Fragment::make(Grid::make(User::query())->title('G')));
        Route::get('fragments/bad-lazy', fn () => Fragment::make(Card::make('c')->tools(Modal::make('o', 't')->lazy('/x'))));
        Route::get('page', fn () => Page::make('Host')->body(
            Card::make('Orders')->tools(
                Modal::make('Details', 'Order details')->lazy('/admin/fragments/details'),
                DialogTable::make('History', 'Order history', '/admin/fragments/history'),
            ),
        ));
    });
    Route::getRoutes()->refreshNameLookups();
});

it('answers 404 without the X-Brume-Fragment header, for browsers and JSON clients alike', function (string $uri) {
    $this->getJson($uri)->assertNotFound()->assertJsonStructure(['message']);
    $this->get($uri)->assertNotFound();
    $this->getJson($uri, ['X-Brume-Fragment' => '0'])->assertNotFound();
    $this->getJson($uri, ['X-Brume-Fragment' => ''])->assertNotFound();
})->with(['/admin/fragments/details', '/admin/fragments/history', '/admin/fragments/alert']);

it('answers a Fragment as JSON validated against FragmentResponse', function () {
    $response = $this->getJson('/admin/fragments/details', FRAGMENT)->assertOk();

    expect($response->json())->toBe([
        'schemaVersion' => '0.4.0',
        'nodes' => [
            ['type' => 'alert', 'tone' => 'warning', 'text' => 'Loaded lazily'],
            ['type' => 'markdown', 'text' => '**md**'],
        ],
    ])
        ->and(JsonSchema::errors($response->json(), 'FragmentResponse'))->toBe([])
        ->and($response->headers->get('Vary'))->toContain('X-Brume-Fragment');
});

it('answers a single widget as a one-node fragment', function () {
    $response = $this->getJson('/admin/fragments/alert', FRAGMENT)->assertOk();

    expect($response->json('nodes'))->toBe([['type' => 'alert', 'tone' => 'info', 'text' => 'single widget']])
        ->and($response->json())->not->toHaveKeys(['page', 'hasMore'])
        ->and(JsonSchema::errors($response->json(), 'FragmentResponse'))->toBe([]);
});

it('answers a Table with page() as a fragment carrying page and hasMore', function () {
    $first = $this->getJson('/admin/fragments/history?page=1', FRAGMENT)->assertOk();
    $second = $this->getJson('/admin/fragments/history?page=2', FRAGMENT)->assertOk();
    $beyond = $this->getJson('/admin/fragments/history?page=3', FRAGMENT)->assertOk();

    expect($first->json('page'))->toBe(1)->and($first->json('hasMore'))->toBeTrue()
        ->and($first->json('nodes.0.type'))->toBe('table')
        ->and($first->json('nodes.0.rows.1.state'))->toBe(['type' => 'link', 'text' => 'open', 'href' => '/orders/2'])
        ->and($second->json('page'))->toBe(2)->and($second->json('hasMore'))->toBeFalse()
        ->and($second->json('nodes.0.rows'))->toHaveCount(1)
        ->and($beyond->json('nodes.0.rows'))->toBe([])->and($beyond->json('nodes.0.empty'))->toBe('Nothing')
        ->and($first->json('nodes.0'))->not->toHaveKeys(['page', 'hasMore']);
    foreach ([$first, $second, $beyond] as $response) {
        expect(JsonSchema::errors($response->json(), 'FragmentResponse'))->toBe([]);
    }
});

it('answers a Table without page() with no paging members', function () {
    $response = $this->getJson('/admin/fragments/plain', FRAGMENT)->assertOk();

    expect($response->json())->not->toHaveKeys(['page', 'hasMore'])
        ->and(JsonSchema::errors($response->json(), 'FragmentResponse'))->toBe([]);
});

it('links a page to its lazy routes and the routes answer what the page promises', function () {
    $page = $this->get('/admin/page')->assertOk()->viewData('page')['props']['envelope']['page'];
    $tools = $page['body'][0]['columns'][0]['children'][0]['tools'];

    expect(array_column($tools, 'type'))->toBe(['modal', 'dialogTable'])
        ->and(JsonSchema::errors(['schemaVersion' => '0.4.0', 'page' => $page], 'PageEnvelope'))->toBe([]);
    $this->getJson($tools[0]['lazyUrl'], FRAGMENT)->assertOk();
    $this->getJson($tools[1]['url'].'?page=1', FRAGMENT)->assertOk()->assertJsonPath('hasMore', true);
});

it('keeps fragment routes behind brume.auth', function () {
    auth('brume')->logout();

    $this->getJson('/admin/fragments/details', FRAGMENT)->assertUnauthorized();
});

it('refuses grid and lazy modal inside a fragment route answer', function (string $uri, string $needle) {
    $this->withoutExceptionHandling();

    expect(thrownMessage(fn () => $this->get($uri, FRAGMENT)))->toContain($needle);
})->with([
    'grid' => ['/admin/fragments/bad-grid', 'Grid'],
    'lazy modal as card tool' => ['/admin/fragments/bad-lazy', '延遲'],
]);

it('reads a safe page number from the request: anything but a positive integer is page 1', function (string $query, int $expected) {
    $response = $this->getJson('/admin/fragments/history'.$query, FRAGMENT)->assertOk();

    expect($response->json('page'))->toBe($expected);
})->with([
    'missing' => ['', 1],
    'zero' => ['?page=0', 1],
    'negative' => ['?page=-1', 1],
    'very negative' => ['?page=-3', 1],
    'text' => ['?page=abc', 1],
    'array' => ['?page[]=2', 1],
    'empty' => ['?page=', 1],
    'decimal' => ['?page=2.5', 1],
    'two' => ['?page=2', 2],
    'padded' => ['?page=02', 2],
    'overflow' => ['?page=99999999999999999999999', 1000000],
]);

it('keeps requestedPage within 1 and a million and works with an explicit request', function () {
    expect(Fragment::requestedPage(Request::create('/x', 'GET', ['page' => '7'])))->toBe(7)
        ->and(Fragment::requestedPage(Request::create('/x', 'GET', ['page' => '5000000'])))->toBe(1000000);
});
