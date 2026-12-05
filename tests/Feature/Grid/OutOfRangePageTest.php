<?php

use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Page\Page;
use Brume\Page\Row;
use Brume\Widgets\Card;
use Illuminate\Support\Facades\Route;
use Workbench\App\Models\Order;

// A Grid GET asking for a page past the last one (a save or delete emptied it and the client
// reloaded the same URL) redirects to the same URL at the last page, so address, rows and pager agree.

/** 25 orders of Ada Lee (10 per page: 3 pages) and 5 of someone else. */
function outOfRangeOrders(): void
{
    foreach (range(1, 30) as $i) {
        Order::factory()->create([
            'number' => sprintf('OR%04d', $i),
            'customer' => $i <= 25 ? 'Ada Lee' : 'Bo Chen',
            'amount' => $i * 10,
            'status' => $i % 2 === 0 ? 'paid' : 'shipped',
            'category' => Order::CATEGORIES[0],
        ]);
    }
}

function outOfRangeGrid(): Grid
{
    $grid = Grid::make(Order::class)->title('Orders')->perPage(10)->quickSearch('customer');
    $grid->column('number');
    $grid->column('amount')->sortable();
    $grid->filters()->in('status', '狀態')->multipleSelect(Order::STATUS_LABELS);
    $grid->exportable('orders');

    return $grid;
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->group(function () {
        Route::brumeGrid('orders', fn () => outOfRangeGrid())->name('brume.orders.index');
        Route::brumePage('summary', fn () => Page::make('Summary')->row(fn (Row $row) => $row->column(12, Card::make('Orders', outOfRangeGrid()))));
    });
});

const OUT_OF_RANGE_QUERY = 'q=Ada+Lee&filter%5Bstatus%5D%5B%5D=paid&filter%5Bstatus%5D%5B%5D=shipped&sort=-amount';

it('redirects a page past the last one to the last page, every other key as it was', function (string $path) {
    outOfRangeOrders();

    $this->get("/admin/{$path}?".OUT_OF_RANGE_QUERY.'&page=9')
        ->assertStatus(302)
        ->assertRedirect("http://localhost/admin/{$path}?".OUT_OF_RANGE_QUERY.'&page=3');

    // The page key keeps its place among the others.
    $this->get("/admin/{$path}?page=9&".OUT_OF_RANGE_QUERY)
        ->assertRedirect("http://localhost/admin/{$path}?page=3&".OUT_OF_RANGE_QUERY);
})->with(['brumeGrid' => 'orders', 'grid embedded in a brumePage' => 'summary']);

it('answers the last page and the pages before it without redirecting', function (string $page, string $first) {
    outOfRangeOrders();

    $grid = $this->get('/admin/orders?'.OUT_OF_RANGE_QUERY.'&page='.$page)->assertOk()
        ->viewData('page')['props']['envelope']['page'];

    expect($grid['pagination']['page'])->toBe((int) $page)
        ->and($grid['pagination']['lastPage'])->toBe(3)
        ->and($grid['rows'][0]['number'])->toBe($first);
})->with([
    'the last page' => ['3', 'OR0005'],
    'a page in range' => ['2', 'OR0015'],
]);

it('redirects an empty list once, to page 1, which then answers', function () {
    $this->get('/admin/orders?q=nobody&page=3')->assertRedirect('http://localhost/admin/orders?q=nobody&page=1');

    $grid = $this->get('/admin/orders?q=nobody&page=1')->assertOk()->viewData('page')['props']['envelope']['page'];

    expect($grid['rows'])->toBe([])
        ->and($grid['pagination'])->toBe(['page' => 1, 'perPage' => 10, 'total' => 0, 'lastPage' => 1]);
});

it('keeps today\'s answer for a page that is not a positive integer', function (string $query) {
    outOfRangeOrders();

    expect($this->get('/admin/orders?'.$query)->assertOk()->viewData('page')['props']['envelope']['page']['pagination']['page'])->toBe(1);
})->with(['page=abc', 'page=0', 'page=-1', 'page=2.5', 'page=', 'page%5B%5D=9']);

it('redirects the Inertia partial reload the client sends after a save, which then follows it', function () {
    outOfRangeOrders();
    $version = $this->get('/admin/orders')->viewData('page')['version'];
    $headers = [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Component' => 'brume/page',
        'X-Inertia-Partial-Data' => 'envelope',
    ];

    // A plain 302: the browser follows it inside the same XHR, keeping these headers.
    $this->get('/admin/orders?'.OUT_OF_RANGE_QUERY.'&page=4', $headers)
        ->assertStatus(302)
        ->assertRedirect('http://localhost/admin/orders?'.OUT_OF_RANGE_QUERY.'&page=3');

    $followed = $this->get('/admin/orders?'.OUT_OF_RANGE_QUERY.'&page=3', $headers)->assertOk()->assertHeader('X-Inertia', 'true');

    // Inertia writes page.url with the query re-encoded (as it always has); the values are the same.
    parse_str((string) parse_url($followed->json('url'), PHP_URL_QUERY), $query);

    expect(parse_url($followed->json('url'), PHP_URL_PATH))->toBe('/admin/orders')
        ->and($query)->toBe(['filter' => ['status' => ['paid', 'shipped']], 'page' => '3', 'q' => 'Ada Lee', 'sort' => '-amount'])
        ->and($followed->json('props'))->toHaveKey('envelope')->not->toHaveKey('brume')
        ->and($followed->json('props.envelope.page.pagination.page'))->toBe(3)
        ->and($followed->json('props.envelope.page.rows.0.number'))->toBe('OR0005');
});

it('leaves the `_brume` export alone', function () {
    outOfRangeOrders();

    $export = $this->get('/admin/orders/_brume/export?export_scope=page&page=99')->assertOk();

    expect($export->headers->get('content-disposition'))->toContain('orders');
});
