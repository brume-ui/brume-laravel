<?php

use Brume\Form\Fields\Tree;
use Brume\Http\Middleware\HandleBrumeRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/** What the UI's adapter request sends for a tree page (fetchJson adds Accept and X-Requested-With). */
const TREE_HEADERS = ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'];

function remoteTreeField(): Tree
{
    return (new Tree('places'))->nodes([
        ['id' => 1, 'name' => 'North', 'parent_id' => 0],
        ['id' => 2, 'name' => 'Taipei', 'parent_id' => 1],
        ['id' => 3, 'name' => 'Central', 'parent_id' => 0],
        ['id' => 4, 'name' => 'South', 'parent_id' => 0],
        ['id' => 5, 'name' => 'Tainan', 'parent_id' => 4],
    ]);
}

beforeEach(function () {
    $this->actingAs(brumeUser(), 'brume');
    // As a host's routes/brume.php declares them: a paged endpoint and a whole-tree endpoint.
    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class, 'brume.auth'])
        ->group(function () {
            Route::get('places', fn (Request $request) => remoteTreeField()
                ->searchTree((string) $request->string('q'), $request->integer('page', 1), 1));
            Route::get('places-all', fn () => remoteTreeField()->treeOptions());
        });
});

it('pages a remote tree until every selected id has a label, as the read-only field does', function () {
    $wanted = ['2', '5'];
    $found = [];
    $requests = 0;
    // The UI's loop: no `page` on the first request, then page=2…, at most 50 pages.
    for ($page = 1; $page <= 50; $page++) {
        $requests++;
        $body = $this->get('/admin/places'.($page > 1 ? '?page='.$page : ''), TREE_HEADERS)->assertOk()->json();
        expect($body['hasMore'])->toBeBool();
        foreach ($body['options'] as $option) {
            expect($option['value'])->toBeString()->and($option['label'])->toBeString()->and($option['depth'])->toBeInt();
            if (in_array($option['value'], $wanted, true)) {
                $found[$option['value']] = $option['label'];
            }
        }
        if (! $body['hasMore'] || count($found) === count($wanted)) {
            break;
        }
    }

    expect($found)->toBe(['2' => 'Taipei', '5' => 'Tainan'])->and($requests)->toBe(3);
});

it('answers a page past the end, and a malformed page, without failing', function () {
    $this->get('/admin/places?page=3', TREE_HEADERS)->assertOk()->assertExactJson([
        'options' => [['value' => '4', 'label' => 'South', 'depth' => 0], ['value' => '5', 'label' => 'Tainan', 'depth' => 1]],
        'hasMore' => false,
    ]);
    $this->get('/admin/places?page=4', TREE_HEADERS)->assertOk()->assertExactJson(['options' => [], 'hasMore' => false]);
    $this->get('/admin/places?page=999999', TREE_HEADERS)->assertOk()->assertExactJson(['options' => [], 'hasMore' => false]);
    // Not a number, zero and negative all read as the first page.
    foreach (['abc', '0', '-2'] as $page) {
        $this->get('/admin/places?page='.$page, TREE_HEADERS)->assertOk()
            ->assertJsonPath('options.0.value', '1')->assertJsonPath('hasMore', true);
    }
    $this->get('/admin/places?q=nothing&page=2', TREE_HEADERS)->assertOk()->assertExactJson(['options' => [], 'hasMore' => false]);
});

it('serves a whole tree without hasMore, which the client reads as a single page', function () {
    $body = $this->get('/admin/places-all', TREE_HEADERS)->assertOk()->json();

    expect($body)->toHaveKey('options')->not->toHaveKey('hasMore')
        ->and(array_column($body['options'], 'value'))->toBe(['1', '2', '3', '4', '5']);
});

it('answers an expired session with a JSON 401 instead of a redirect', function () {
    Auth::guard('brume')->logout();

    $this->get('/admin/places', TREE_HEADERS)->assertUnauthorized()->assertJsonStructure(['message']);
    $this->get('/admin/places?page=2', TREE_HEADERS)->assertUnauthorized();
});
