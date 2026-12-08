<?php

use Brume\Facades\Brume;
use Brume\Models\OperationLog;
use Illuminate\Support\Facades\Route;

/** One row as the logger would write it; created_at set by hand so the order is known. */
function oplogRow(array $attributes): OperationLog
{
    $log = new OperationLog;
    $log->forceFill(['username' => 'admin', 'event' => 'update', 'ip' => '127.0.0.1', ...$attributes]);
    $log->save();

    return $log;
}

/** The serialized list page of /admin/auth/logs (with $query) for the signed-in user. */
function oplogPage(array $query = []): array
{
    $uri = '/admin/auth/logs'.($query === [] ? '' : '?'.http_build_query($query));

    return test()->get($uri)->assertOk()->viewData('page')['props']['envelope']['page'];
}

/** @return array<int|string, array<string, mixed>> list rows by id */
function oplogRows(array $page): array
{
    return array_column($page['rows'], null, 'id');
}

beforeEach(function () {
    app()->setLocale('zh_TW');
});

it('registers the page under brume.auth.logs with the reserved brume.logs key, view only', function () {
    expect(Route::has('brume.auth.logs.index'))->toBeTrue()
        ->and(route('brume.auth.logs.index', absolute: false))->toBe('/admin/auth/logs')
        ->and(Route::getRoutes()->getByName('brume.auth.logs.index')->gatherMiddleware())->toContain('brume.auth', 'brume.authorize');

    $resource = Brume::permissions()->resource('brume.logs');
    expect($resource['label'])->toBe('操作紀錄')
        ->and(array_column($resource['abilities'], 'key'))->toBe(['view']);
});

it('lists logs newest first with translated events and resource labels', function () {
    $this->actingAs(brumeUser(), 'brume');
    $old = oplogRow(['event' => 'login', 'created_at' => '2026-12-01 08:00:00']);
    $tieA = oplogRow(['event' => 'update', 'resource' => 'brume.users', 'permission' => 'brume.users.update', 'record_key' => str_repeat('k', 60), 'created_at' => '2026-12-02 09:30:15']);
    $tieB = oplogRow(['event' => 'export', 'resource' => 'gone', 'created_at' => '2026-12-02 09:30:15']);
    $custom = oplogRow(['event' => 'my_event', 'created_at' => '2026-11-30 00:00:00']);

    $page = oplogPage();
    $rows = oplogRows($page);

    expect(array_column($page['rows'], 'id'))->toBe([$tieB->id, $tieA->id, $old->id, $custom->id])
        ->and(array_column($page['columns'], 'label'))->toBe(['時間', '帳號', '事件', '資源', '權限', '對象', 'IP', '修改內容'])
        ->and($page['title'])->toBe('操作紀錄')
        ->and($rows[$tieA->id])->toMatchArray([
            'created_at' => '2026-12-02 09:30:15', 'username' => 'admin', 'event' => '修改', 'resource' => '管理員',
            'permission' => 'brume.users.update', 'record_key' => str_repeat('k', 60), 'ip' => '127.0.0.1',
        ])
        ->and($rows[$tieB->id])->toMatchArray(['event' => '匯出', 'resource' => 'gone'])
        ->and($rows[$old->id])->toMatchArray(['event' => '登入', 'resource' => null])
        ->and($rows[$custom->id]['event'])->toBe('my_event')
        ->and(collect($page['columns'])->firstWhere('key', 'record_key')['display'])->toBe(['type' => 'limit', 'length' => 40]);

    // The renderer's locale cookie: the labels follow the request's locale.
    $this->withUnencryptedCookie('brume_locale', 'en');
    expect(oplogRows(oplogPage())[$tieA->id])->toMatchArray(['event' => 'Update', 'resource' => 'Admins']);
});

it('filters by username, time range, resource and event', function () {
    $this->actingAs(brumeUser(), 'brume');
    $a = oplogRow(['username' => 'alice', 'event' => 'update', 'resource' => 'brume.users', 'created_at' => '2026-12-01 10:00:00']);
    $b = oplogRow(['username' => 'bob', 'event' => 'delete', 'resource' => 'brume.roles', 'created_at' => '2026-12-03 10:00:00']);
    $c = oplogRow(['username' => 'alicia', 'event' => 'login', 'created_at' => '2026-12-05 10:00:00']);

    $ids = fn (array $filter) => array_column(oplogPage(['filter' => $filter])['rows'], 'id');

    expect($ids(['username' => 'ali']))->toBe([$c->id, $a->id])
        ->and($ids(['created_at' => ['start' => '2026-12-02 00:00:00', 'end' => '2026-12-04 23:59:59']]))->toBe([$b->id])
        ->and($ids(['resource' => 'brume.users']))->toBe([$a->id])
        ->and($ids(['event' => 'login']))->toBe([$c->id])
        ->and($ids(['username' => 'ali', 'event' => 'update']))->toBe([$a->id]);

    $filters = collect(oplogPage()['filters']['items']);
    expect($filters->pluck('label', 'key')->all())->toBe(['username' => '帳號', 'created_at' => '時間', 'resource' => '資源', 'event' => '事件'])
        ->and($filters->firstWhere('key', 'created_at')['input'])->toBe(['type' => 'range', 'of' => 'datetime']);
});

it('offers the resources present and every event as filter options', function () {
    $this->actingAs(brumeUser(), 'brume');
    oplogRow(['resource' => 'brume.users']);
    oplogRow(['resource' => 'gone']);
    oplogRow(['resource' => 'brume.users']);
    oplogRow(['resource' => null, 'event' => 'login']);

    $filters = collect(oplogPage()['filters']['items']);
    $options = fn (string $key) => collect($filters->firstWhere('key', $key)['input']['options'])->pluck('label', 'value')->all();

    expect($options('resource'))->toBe(['brume.users' => '管理員', 'gone' => 'gone'])
        ->and(array_keys($options('event')))->toBe(OperationLog::EVENTS)
        ->and($options('event')['quick_create'])->toBe('快速新增');
});

it('leaves the resource filter out while no row has a resource', function () {
    $this->actingAs(brumeUser(), 'brume');
    oplogRow(['event' => 'login']);

    expect(array_column(oplogPage()['filters']['items'], 'key'))->toBe(['username', 'created_at', 'event']);
});

it('shows a before/after table in the dialog', function () {
    $this->actingAs(brumeUser(), 'brume');
    $log = oplogRow(['event' => 'update', 'changes' => [
        'name' => ['old' => 'Ada', 'new' => 'Grace'],
        'password' => ['old' => '***', 'new' => '***'],
        'tags' => ['old' => null, 'new' => ['a', 'b']],
        'count' => ['old' => 1, 'new' => 2],
    ]]);
    $none = oplogRow(['event' => 'delete', 'changes' => null]);

    $page = oplogPage();
    $rows = oplogRows($page);
    $column = collect($page['columns'])->firstWhere('key', 'changes');
    $content = $rows[$log->id]['_meta']['content']['changes'];

    expect($column['display'])->toBe(['type' => 'modal', 'title' => '修改內容'])
        ->and($rows[$log->id]['changes'])->toBeNull()
        ->and(array_column($content['columns'], 'label'))->toBe(['欄位', '修改前', '修改後'])
        ->and($content['rows'])->toEqualCanonicalizing([
            ['field' => 'name', 'old' => 'Ada', 'new' => 'Grace'],
            ['field' => 'password', 'old' => '***', 'new' => '***'],
            ['field' => 'tags', 'old' => '', 'new' => "[\n    \"a\",\n    \"b\"\n]"],
            ['field' => 'count', 'old' => '1', 'new' => '2'],
        ])
        ->and($rows[$none->id]['_meta']['content'] ?? null)->toBeNull();
});

it('shows action and export changes as key/value', function () {
    $this->actingAs(brumeUser(), 'brume');
    $action = oplogRow(['event' => 'action', 'changes' => ['action' => 'approve', 'input' => ['note' => '好', 'api_token' => '***']]]);
    $export = oplogRow(['event' => 'export', 'changes' => ['scope' => 'all', 'filters' => [], 'search' => 'x/y', 'count' => 3]]);

    $rows = oplogRows(oplogPage());
    $actionContent = $rows[$action->id]['_meta']['content']['changes'];

    expect(array_column($actionContent['columns'], 'label'))->toBe(['欄位', '內容'])
        ->and($actionContent['rows'])->toEqualCanonicalizing([
            ['key' => 'action', 'value' => 'approve'],
            ['key' => 'input', 'value' => "{\n    \"note\": \"好\",\n    \"api_token\": \"***\"\n}"],
        ])
        ->and($rows[$export->id]['_meta']['content']['changes']['rows'])->toEqualCanonicalizing([
            ['key' => 'scope', 'value' => 'all'],
            ['key' => 'filters', 'value' => '[]'],
            ['key' => 'search', 'value' => 'x/y'],
            ['key' => 'count', 'value' => '3'],
        ]);
});

it('offers no write endpoints', function () {
    $this->actingAs(brumeUser(), 'brume');
    $log = oplogRow(['event' => 'login']);
    $page = oplogPage();

    expect($page)->not->toHaveKey('createUrl')
        ->and($page['rowActions'] ?? [])->toBe([])
        ->and($page['batchActions'] ?? [])->toBe([])
        ->and($page['exportable'] ?? false)->toBeFalse()
        ->and(collect($page['columns'])->whereNotNull('editor')->all())->toBe([]);

    $refused = fn ($response) => expect($response->status())->toBeIn([404, 405]);
    $refused($this->post('/admin/auth/logs'));
    $refused($this->get('/admin/auth/logs/create'));
    $refused($this->get("/admin/auth/logs/{$log->id}/edit"));
    $refused($this->put("/admin/auth/logs/{$log->id}"));
    $refused($this->delete("/admin/auth/logs/{$log->id}"));
    $refused($this->get('/admin/auth/logs/_brume/export'));
    $refused($this->postJson('/admin/auth/logs/_brume/actions/delete', ['target' => 'row', 'ids' => [$log->id]]));
    $refused($this->postJson('/admin/auth/logs/_brume/quick-create', ['username' => 'x']));
    $refused($this->patchJson("/admin/auth/logs/_brume/cells/{$log->id}", ['column' => 'username', 'value' => 'x']));
    $refused($this->postJson('/admin/auth/logs/_brume/reorder', ['ids' => [$log->id]]));

    expect(OperationLog::query()->whereKey($log->id)->value('username'))->toBe('admin')
        ->and(OperationLog::query()->count())->toBe(1);
});

it('is super only until granted', function () {
    $this->get('/admin/auth/logs')->assertRedirect('/admin/login');

    $this->actingAs(brumeUserWith(['brume.users.view'], ['username' => 'support']), 'brume');
    $this->get('/admin/auth/logs')->assertForbidden();

    $this->actingAs(brumeUserWith(['brume.logs.view'], ['username' => 'auditor']), 'brume');
    $this->get('/admin/auth/logs')->assertOk();
});

it('sends a guest to login and refuses support on every route of the page, the _brume endpoints included', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->uri() === 'admin/auth/logs' || str_starts_with($route->uri(), 'admin/auth/logs/'));
    $requests = $routes->flatMap(fn ($route) => collect($route->methods())
        ->reject(fn (string $method) => $method === 'HEAD')
        ->map(fn (string $method) => [$method, '/'.preg_replace('/\{[^}]+\}/', 'x', $route->uri())]))
        ->values();

    // brumeGrid adds no middleware of its own: the hand-added brume.auth and brume.authorize must reach every endpoint.
    expect($requests->map(fn (array $r) => implode(' ', $r))->all())->toContain(
        'GET /admin/auth/logs',
        'GET /admin/auth/logs/_brume/export',
        'GET /admin/auth/logs/_brume/options/x',
        'GET /admin/auth/logs/_brume/reorder',
        'POST /admin/auth/logs/_brume/reorder',
        'POST /admin/auth/logs/_brume/actions/x',
        'POST /admin/auth/logs/_brume/quick-create',
        'PATCH /admin/auth/logs/_brume/cells/x',
    );

    foreach ($requests as [$method, $uri]) {
        $this->call($method, $uri)->assertRedirect('/admin/login');
    }

    $this->actingAs(brumeUserWith(['brume.users.view', 'orders.view'], ['username' => 'support']), 'brume');
    foreach ($requests as [$method, $uri]) {
        expect($this->call($method, $uri)->status())->toBeIn([403, 404], "{$method} {$uri}");
    }
});
