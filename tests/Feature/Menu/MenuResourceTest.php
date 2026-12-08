<?php

use Brume\BrumeServiceProvider;
use Brume\Facades\Brume;
use Brume\Menu\MenuBuilder;
use Brume\Models\MenuItem;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    app()->setLocale('zh_TW');
    // A catalog with orders.* and the audit page next to the package's own pages.
    config(['brume.routes.host' => dirname(__DIR__, 2).'/fixtures/permission-routes.php']);
    (fn () => $this->registerRoutes())->call(app()->getProvider(BrumeServiceProvider::class));
    app('router')->getRoutes()->refreshNameLookups();
    MenuItem::query()->delete(); // the migration imported the package default
});

function mrItem(array $attributes): MenuItem
{
    return MenuItem::query()->forceCreate(['enabled' => true, 'type' => 'page', ...$attributes]);
}

function mrPage(string $uri = '/admin/auth/menu'): array
{
    return test()->get($uri)->assertOk()->viewData('page')['props']['envelope']['page'];
}

/** @return array<int, array<string, mixed>> rows by id */
function mrRows(array $page): array
{
    return array_column($page['rows'], null, 'id');
}

/** @return array<string, array<string, mixed>> the form's fields by name */
function mrFields(array $nodes): array
{
    $fields = [];
    $walk = function (array $node) use (&$walk, &$fields) {
        if (($node['type'] ?? null) === 'field' && isset($node['field']['name'])) {
            $fields[$node['field']['name']] = $node['field'];

            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $walk($child);
            }
        }
    };
    $walk($nodes);

    return $fields;
}

function mrForm(string $uri): array
{
    return test()->getJson($uri, ['X-Brume-Form' => '1'])->assertOk()->json('page');
}

/** PUT the edit form's values with $changes, as the page submits them. */
function mrUpdate(MenuItem $item, array $changes): TestResponse
{
    $values = mrForm("/admin/auth/menu/{$item->id}/edit")['values'];

    return test()->putJson("/admin/auth/menu/{$item->id}", ['values' => [...$values, ...$changes]]);
}

/** A small menu: 系統管理 (group) > 管理員 (page), 訂單 (root page), 說明 (root link). */
function mrMenu(): array
{
    $system = mrItem(['type' => 'group', 'title' => 'brume::menu.system', 'icon' => 'settings', 'order' => 1]);
    $users = mrItem(['title' => 'brume::menu.users', 'target' => 'brume.users', 'icon' => 'users', 'parent_id' => $system->id, 'order' => 1]);
    $orders = mrItem(['title' => '訂單', 'target' => 'orders', 'order' => 2]);
    $help = mrItem(['type' => 'link', 'title' => '說明', 'target' => 'https://example.com/help', 'permission' => 'orders.view', 'order' => 3]);

    return compact('system', 'users', 'orders', 'help');
}

/** @return array<int, array{parent_id: ?int, order: ?int}> */
function mrStructure(): array
{
    return MenuItem::query()->orderBy('id')->get()->mapWithKeys(fn (MenuItem $item) => [$item->id => ['parent_id' => $item->parent_id, 'order' => $item->order]])->all();
}

it('registers the menu page under brume.auth.menu.* with the reserved brume.menu key', function () {
    expect(Route::has('brume.auth.menu.index'))->toBeTrue()
        ->and(route('brume.auth.menu.index', absolute: false))->toBe('/admin/auth/menu')
        ->and(Route::getRoutes()->getByName('brume.auth.menu.update')->gatherMiddleware())->toContain('brume.auth', 'brume.authorize')
        ->and(Brume::permissions()->resource('brume.menu')['label'])->toBe('選單');
});

it('lists the menu as a tree with add-child only on groups', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();
    mrItem(['title' => '舊頁面', 'target' => 'gone', 'order' => 4, 'enabled' => false]);

    $envelope = $this->get('/admin/auth/menu')->assertOk()->viewData('page')['props']['envelope'];
    $page = $envelope['page'];
    $rows = mrRows($page);

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([])
        ->and($page['title'])->toBe('選單')
        ->and(array_column($page['columns'], 'label'))->toBe(['名稱', '狀態', '類型', '目標', '需要的權限', '圖示'])
        ->and($page['ordering'])->toMatchArray(['mode' => 'tree', 'maxDepth' => 2])
        ->and($rows[$m['system']->id]['title'])->toBe('系統管理')
        ->and($rows[$m['system']->id]['type'])->toBe('群組')
        ->and($rows[$m['users']->id]['title'])->toBe('管理員')
        ->and($rows[$m['users']->id]['type'])->toBe('頁面')
        ->and($rows[$m['users']->id]['target'])->toBe('管理員')
        ->and($rows[$m['orders']->id]['target'])->toBe('訂單')
        ->and($rows[$m['help']->id]['type'])->toBe('連結')
        ->and($rows[$m['help']->id]['target'])->toBe('https://example.com/help')
        ->and($rows[$m['help']->id]['permission'])->toBe('訂單 · 檢視')
        ->and($rows[$m['users']->id]['icon'])->toBe('users')
        ->and(collect($rows)->firstWhere('title', '舊頁面')['enabled'])->toBe('已停用')
        ->and($rows[$m['orders']->id]['enabled'])->toBeNull()
        ->and($rows[$m['system']->id]['_meta']['actions'])->toContain('add-child')
        ->and($rows[$m['users']->id]['_meta']['actions'])->not->toContain('add-child')
        ->and($rows[$m['orders']->id]['_meta']['actions'])->not->toContain('add-child')
        ->and($rows[$m['help']->id]['_meta']['actions'])->not->toContain('add-child');
});

it('creates a page, a link and a group, each last among its siblings', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();

    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'page', 'title' => '稽核', 'icon' => 'scroll', 'page' => 'audit', 'parent_id' => (string) $m['system']->id, 'enabled' => true]])->assertOk();
    $audit = MenuItem::query()->where('title', '稽核')->firstOrFail();
    expect($audit->only(['type', 'target', 'icon', 'parent_id', 'order', 'permission', 'enabled']))
        ->toBe(['type' => 'page', 'target' => 'audit', 'icon' => 'scroll', 'parent_id' => $m['system']->id, 'order' => 2, 'permission' => null, 'enabled' => true]);

    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'link', 'title' => '報表', 'target' => '/reports', 'permission' => 'orders.view', 'enabled' => true]])->assertOk();
    $reports = MenuItem::query()->where('title', '報表')->firstOrFail();
    expect($reports->only(['type', 'target', 'permission', 'parent_id', 'order']))
        ->toBe(['type' => 'link', 'target' => '/reports', 'permission' => 'orders.view', 'parent_id' => null, 'order' => 4]);

    // A group never has a parent, whatever is submitted.
    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'group', 'title' => '工具', 'parent_id' => (string) $m['system']->id, 'enabled' => true]])->assertOk();
    $tools = MenuItem::query()->where('title', '工具')->firstOrFail();
    expect($tools->only(['type', 'target', 'permission', 'parent_id', 'order']))
        ->toBe(['type' => 'group', 'target' => null, 'permission' => null, 'parent_id' => null, 'order' => 5]);

    // Required: the title, the page of a page item, the url of a link.
    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'page', 'title' => '', 'page' => 'audit']])->assertUnprocessable()->assertJsonValidationErrors('title');
    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'page', 'title' => '空']])->assertUnprocessable()->assertJsonValidationErrors('page');
    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'link', 'title' => '空']])->assertUnprocessable()->assertJsonValidationErrors('target');
    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'page', 'title' => '亂指', 'page' => 'no-such-page']])->assertUnprocessable()->assertJsonValidationErrors('page');
});

it('offers the form fields with the exact copy, and the parent prefilled from add-child', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();

    $response = $this->getJson("/admin/auth/menu/create?_brume_parent={$m['system']->id}", ['X-Brume-Form' => '1'])->assertOk()->json();
    $create = $response['page'];
    $fields = mrFields($create['form']['nodes']);
    $edit = $this->getJson("/admin/auth/menu/{$m['help']->id}/edit", ['X-Brume-Form' => '1'])->assertOk()->json();

    expect(JsonSchema::errors($response, 'PageEnvelope'))->toBe([])
        ->and(JsonSchema::errors($edit, 'PageEnvelope'))->toBe([])
        ->and(array_map(fn ($f) => $f['label'], $fields))->toBe([
            'type' => '類型', 'title' => '名稱', 'icon' => '圖示', 'page' => '頁面', 'target' => '網址', 'permission' => '需要的權限', 'parent_id' => '上層', 'enabled' => '啟用',
        ])
        ->and(array_column($fields['type']['options'], 'label', 'value'))->toBe(['page' => '頁面', 'link' => '連結', 'group' => '群組'])
        ->and(array_column($fields['page']['options'], 'label', 'value'))->toMatchArray(['audit' => '稽核', 'brume.menu' => '選單'])
        ->and(array_column($fields['permission']['options'], 'label', 'value'))->toMatchArray(['orders.view' => '訂單 · 檢視', 'orders.refund' => '訂單 · 退款'])
        // Root groups only.
        ->and(array_column($fields['parent_id']['options'], 'label', 'value'))->toBe([(string) $m['system']->id => '系統管理'])
        ->and((string) $create['values']['parent_id'])->toBe((string) $m['system']->id)
        ->and($create['values']['type'])->toBe('page');
});

it('rejects unsafe link urls', function (string $url) {
    $this->actingAs(brumeUser(), 'brume');

    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'link', 'title' => '壞連結', 'target' => $url]])
        ->assertUnprocessable()->assertJsonValidationErrors('target');
    expect(MenuItem::query()->where('title', '壞連結')->exists())->toBeFalse();
})->with(['javascript:alert(1)', '//evil.example', 'data:text/html,<script>alert(1)</script>', '/\\evil.example', "/\t/evil.example", 'ftp://example.com', 'example.com', 'JavaScript:alert(1)']);

it('rejects unsafe link urls on update and keeps the stored url', function (string $url) {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();

    mrUpdate($m['help'], ['target' => $url])->assertUnprocessable()->assertJsonValidationErrors('target');
    expect($m['help']->fresh()->target)->toBe('https://example.com/help');
})->with(['javascript:alert(1)', '//evil.example', 'data:text/html,<script>alert(1)</script>', '/\\evil.example', "/\t/evil.example", 'JavaScript:alert(1)']);

it('explains why an item whose stored parent is not a root group cannot be saved as it is', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();
    // Hand-edited data: a page under a page, and an orphan whose parent row is gone.
    $underPage = mrItem(['title' => '頁下頁', 'target' => 'audit', 'parent_id' => $m['orders']->id, 'order' => 1]);
    $orphan = mrItem(['type' => 'link', 'title' => '孤兒', 'target' => '/reports', 'parent_id' => 9999, 'order' => 1]);
    $explained = '原本的上層已不存在或不是最上層的群組，請重新選擇上層。';

    foreach ([$underPage, $orphan] as $item) {
        $response = mrUpdate($item, ['title' => $item->title.' 改'])->assertUnprocessable();
        expect($response->json('errors.parent_id'))->toBe([$explained])
            ->and($item->fresh()->title)->toBe($item->title);
    }

    // Another invalid parent still gets the plain message; choosing a valid one (or none) saves.
    expect(mrUpdate($underPage, ['parent_id' => (string) $m['help']->id])->assertUnprocessable()->json('errors.parent_id'))->not->toBe([$explained]);
    mrUpdate($underPage, ['parent_id' => (string) $m['system']->id])->assertOk();
    mrUpdate($orphan, ['parent_id' => null])->assertOk();
    expect($underPage->fresh()->parent_id)->toBe($m['system']->id)
        ->and($orphan->fresh()->parent_id)->toBeNull();
});

it('accepts http, https and single-slash link urls', function (string $url) {
    $this->actingAs(brumeUser(), 'brume');

    $this->postJson('/admin/auth/menu', ['values' => ['type' => 'link', 'title' => '好連結', 'target' => $url]])->assertOk();
    expect(MenuItem::query()->where('title', '好連結')->value('target'))->toBe($url);
})->with(['http://example.com', 'https://example.com/a?b=1', 'HTTPS://example.com', '/reports', '/']);

it('rejects a parent that is not a root group', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();
    $nested = mrItem(['type' => 'group', 'title' => '巢狀群組', 'parent_id' => $m['system']->id, 'order' => 2]);

    foreach ([$m['orders'], $m['help'], $m['users'], $nested] as $parent) {
        $this->postJson('/admin/auth/menu', ['values' => ['type' => 'page', 'title' => '子項', 'page' => 'audit', 'parent_id' => (string) $parent->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    }
    mrUpdate($m['orders'], ['parent_id' => (string) $m['help']->id])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    expect(MenuItem::query()->where('title', '子項')->exists())->toBeFalse()
        ->and($m['orders']->fresh()->parent_id)->toBeNull();

    // A root group is fine; moving an item there puts it last (after 管理員 and 巢狀群組).
    mrUpdate($m['orders'], ['parent_id' => (string) $m['system']->id])->assertOk();
    expect($m['orders']->fresh()->only(['parent_id', 'order', 'target']))->toBe(['parent_id' => $m['system']->id, 'order' => 3, 'target' => 'orders']);

    // Editing a link keeps its permission and url unless changed.
    mrUpdate($m['help'], ['target' => '/reports'])->assertOk();
    expect($m['help']->fresh()->only(['type', 'target', 'permission', 'parent_id']))->toBe(['type' => 'link', 'target' => '/reports', 'permission' => 'orders.view', 'parent_id' => null]);
});

it('refuses dragging a group into a group or under a page', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();
    $tools = mrItem(['type' => 'group', 'title' => '工具', 'order' => 4]);
    $before = mrStructure();

    foreach ([
        ['id' => $tools->id, 'parent' => $m['system']->id],   // a group into a group
        ['id' => $m['help']->id, 'parent' => $m['orders']->id], // a link under a page
        ['id' => $m['orders']->id, 'parent' => $m['help']->id], // a page under a link
    ] as $move) {
        $this->postJson('/admin/auth/menu/_brume/reorder', $move)->assertUnprocessable()->assertJsonValidationErrors('parent');
        expect(mrStructure())->toBe($before);
    }

    // Allowed moves still save: a page into a group, a child back to the roots.
    $this->postJson('/admin/auth/menu/_brume/reorder', ['id' => $m['orders']->id, 'parent' => $m['system']->id])->assertOk();
    $this->postJson('/admin/auth/menu/_brume/reorder', ['id' => $m['users']->id, 'parent' => null])->assertOk();
    expect($m['orders']->fresh()->parent_id)->toBe($m['system']->id)
        ->and($m['users']->fresh()->parent_id)->toBeNull();
});

it('keeps an untouched translation-key title', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();

    $edit = mrForm("/admin/auth/menu/{$m['users']->id}/edit");
    expect($edit['values']['title'])->toBe('管理員');

    mrUpdate($m['users'], ['title' => '管理員', 'icon' => 'user'])->assertOk();
    expect($m['users']->fresh()->only(['title', 'icon']))->toBe(['title' => 'brume::menu.users', 'icon' => 'user']);

    mrUpdate($m['users'], ['title' => '帳號管理'])->assertOk();
    expect($m['users']->fresh()->title)->toBe('帳號管理');
});

it('keeps the stored type on edit', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();

    $fields = mrFields(mrForm("/admin/auth/menu/{$m['system']->id}/edit")['form']['nodes']);
    expect($fields['type']['readOnly'] ?? $fields['type']['disabled'] ?? false)->toBeTrue();

    // A group with children cannot become a page: the submitted type is ignored.
    mrUpdate($m['system'], ['type' => 'page', 'page' => 'audit', 'title' => '系統管理'])->assertOk();
    expect($m['system']->fresh()->only(['type', 'target', 'title']))->toBe(['type' => 'group', 'target' => null, 'title' => 'brume::menu.system']);
});

it('disables and enables an item, and the menu follows', function () {
    $m = mrMenu();
    $this->actingAs($admin = brumeUser(), 'brume');

    $rows = mrRows(mrPage());
    expect($rows[$m['orders']->id]['_meta']['actions'])->toContain('disable')->not->toContain('enable');

    $this->postJson('/admin/auth/menu/_brume/actions/disable', ['target' => 'row', 'ids' => [$m['orders']->id]])->assertOk();
    expect($m['orders']->fresh()->enabled)->toBeFalse();
    app(MenuBuilder::class)->flush();
    expect(array_column(app(MenuBuilder::class)->itemsFor($admin), 'title'))->not->toContain('訂單');

    $rows = mrRows(mrPage());
    expect($rows[$m['orders']->id]['_meta']['actions'])->toContain('enable')->not->toContain('disable');
    $this->postJson('/admin/auth/menu/_brume/actions/disable', ['target' => 'row', 'ids' => [$m['orders']->id]])->assertForbidden();

    $this->postJson('/admin/auth/menu/_brume/actions/enable', ['target' => 'row', 'ids' => [$m['orders']->id]])->assertOk();
    expect($m['orders']->fresh()->enabled)->toBeTrue();
});

it('hides and refuses delete on a group with children', function () {
    $this->actingAs(brumeUser(), 'brume');
    $m = mrMenu();
    $empty = mrItem(['type' => 'group', 'title' => '空群組', 'order' => 4]);

    $page = mrPage();
    $rows = mrRows($page);
    expect($rows[$m['system']->id]['_meta']['actions'])->not->toContain('delete')
        ->and($rows[$empty->id]['_meta']['actions'])->toContain('delete')
        ->and($rows[$m['users']->id]['_meta']['actions'])->toContain('delete')
        ->and($page['actions']['batch'])->toBe([]);

    $this->postJson('/admin/auth/menu/_brume/actions/delete', ['target' => 'row', 'ids' => [$m['system']->id]])->assertForbidden();
    expect(MenuItem::query()->find($m['system']->id))->not->toBeNull();

    $this->postJson('/admin/auth/menu/_brume/actions/delete', ['target' => 'row', 'ids' => [$empty->id]])->assertOk();
    $this->postJson('/admin/auth/menu/_brume/actions/delete', ['target' => 'row', 'ids' => [$m['users']->id]])->assertOk();
    expect(MenuItem::query()->whereKey([$empty->id, $m['users']->id])->exists())->toBeFalse();

    // Its last child gone, the group may go too.
    $this->postJson('/admin/auth/menu/_brume/actions/delete', ['target' => 'row', 'ids' => [$m['system']->id]])->assertOk();
});

it('shows 頁面不存在 for a stale page and lets it be retargeted', function () {
    $this->actingAs(brumeUser(), 'brume');
    $stale = mrItem(['title' => '舊報表', 'target' => 'retired.reports', 'order' => 1]);

    expect(mrRows(mrPage())[$stale->id]['target'])->toBe('頁面不存在');
    $targetColumn = collect(mrPage()['columns'])->firstWhere('key', 'target');
    expect(json_encode($targetColumn['display'] ?? []))->toContain('danger');

    $edit = mrForm("/admin/auth/menu/{$stale->id}/edit");
    $options = array_column(mrFields($edit['form']['nodes'])['page']['options'], 'label', 'value');
    expect($edit['values']['page'])->toBe('retired.reports')
        ->and($options['retired.reports'])->toBe('頁面不存在')
        // Only this item's own stale key is offered.
        ->and(array_column(mrFields(mrForm('/admin/auth/menu/create')['form']['nodes'])['page']['options'], 'value'))->not->toContain('retired.reports');

    // Saving other fields keeps the stale key; a new target replaces it.
    mrUpdate($stale, ['title' => '舊報表 2'])->assertOk();
    expect($stale->fresh()->target)->toBe('retired.reports');
    mrUpdate($stale, ['page' => 'audit'])->assertOk();
    expect($stale->fresh()->target)->toBe('audit');
});

it('is super only until granted', function () {
    $m = mrMenu();

    $this->actingAs(brumeUserWith(['orders.view']), 'brume');
    $this->get('/admin/auth/menu')->assertForbidden();
    $this->postJson('/admin/auth/menu/_brume/reorder', ['id' => $m['orders']->id, 'parent' => null])->assertForbidden();

    $this->actingAs(brumeUserWith(['brume.menu.view'], ['username' => 'viewer']), 'brume');
    $page = mrPage();
    expect($page['resource'])->not->toHaveKey('editUrl')
        ->and($page['resource'])->not->toHaveKey('createUrl')
        ->and(mrRows($page)[$m['orders']->id]['_meta'] ?? [])->not->toHaveKey('editUrl');
    $this->getJson("/admin/auth/menu/{$m['orders']->id}/edit", ['X-Brume-Form' => '1'])->assertForbidden();
    $this->putJson("/admin/auth/menu/{$m['orders']->id}", ['values' => ['title' => '改']])->assertForbidden();
    $this->postJson('/admin/auth/menu/_brume/actions/disable', ['target' => 'row', 'ids' => [$m['orders']->id]])->assertForbidden();
});

it('shows the menu page to super admins in 系統管理 once it has a route', function () {
    $this->actingAs($admin = brumeUser(), 'brume');
    mrItem(['type' => 'group', 'title' => 'brume::menu.system', 'order' => 1]);
    $system = MenuItem::query()->firstOrFail();
    mrItem(['title' => 'brume::menu.menu', 'target' => 'brume.menu', 'parent_id' => $system->id, 'order' => 1]);

    $menu = app(MenuBuilder::class)->itemsFor($admin);
    expect($menu[0]['children'][0])->toMatchArray(['title' => '選單', 'url' => '/admin/auth/menu']);
});
