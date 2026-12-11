<?php

use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Models\MenuItem;
use Brume\Models\OperationLog;
use Brume\Models\Setting;
use Brume\Settings\Branding;
use Brume\Settings\SettingsForm;
use Brume\Settings\SettingsStore;
use Brume\Support\Color;
use Brume\Tests\Support\JsonSchema;
use Brume\Uploads\TempUpload;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Workbench\App\Providers\WorkbenchServiceProvider;

beforeEach(function () {
    app()->setLocale('zh_TW');
    config(['brume.settings.cache_store' => 'array']);
});

/** The settings form page (JSON, as the form dialog asks for it) for the signed-in user. */
function settingsPage(): array
{
    return test()->getJson('/admin/auth/settings', ['X-Brume-Form' => '1'])->assertOk()->json('page');
}

/** @return array<string, array<string, mixed>> every field schema of $nodes, keyed by name, at any depth */
function settingsFields(array $nodes): array
{
    $fields = [];
    foreach ($nodes as $node) {
        if (isset($node['field'])) {
            $fields[$node['field']['name']] = $node['field'];
        }
        $fields += settingsFields($node['children'] ?? []);
    }

    return $fields;
}

/** The PUT the form page sends. */
function saveSettings(array $values)
{
    return test()->putJson('/admin/auth/settings', ['values' => $values]);
}

function shopSettings(): void
{
    Brume::settingsForm(WorkbenchServiceProvider::shopSettings(...));
}

it('renders the built-in section as a page form without tabs, with stored values', function () {
    app(SettingsStore::class)->put(['brume.name' => 'Acme', 'brume.accent' => '#123456', 'brume.menu_position' => 'top']);
    $this->actingAs(brumeUser(), 'brume');

    $page = settingsPage();

    expect($page['type'])->toBe('form')
        ->and($page['formId'])->toBe('brume-settings')
        ->and($page['title'])->toBe('設定')
        ->and($page['presentation'])->toBe('page')
        ->and($page['submit'])->toMatchArray(['method' => 'put', 'url' => '/admin/auth/settings'])
        ->and($page['form'])->not->toHaveKey('sections')
        ->and(array_column($page['form']['nodes'], 'title'))->toBe(['後台'])
        ->and(array_keys(settingsFields($page['form']['nodes'])))->toBe(['brume.name', 'brume.logo', 'brume.accent', 'brume.menu_position'])
        ->and(array_column(settingsFields($page['form']['nodes']), 'label'))->toBe(['後台名稱', 'Logo', '主色', '選單位置'])
        ->and(settingsFields($page['form']['nodes'])['brume.menu_position']['options'])->toBe([['value' => '', 'label' => '依設定檔（側邊）'], ['value' => 'side', 'label' => '側邊'], ['value' => 'top', 'label' => '上方']])
        ->and($page['values'])->toEqual(['brume' => ['name' => 'Acme', 'logo' => null, 'accent' => '#123456', 'menu_position' => 'top']]);
});

it('adds developer sections as tabs after 後台, with their stored values and defaults', function () {
    shopSettings();
    app(SettingsStore::class)->put(['shop.phone' => '02-1234']);
    $this->actingAs(brumeUser(), 'brume');

    $page = settingsPage();

    expect($page['form']['sections'])->toBe('tabs')
        ->and(array_column($page['form']['nodes'], 'title'))->toBe(['後台', '商店'])
        ->and(array_keys(settingsFields($page['form']['nodes'])))->toBe(['brume.name', 'brume.logo', 'brume.accent', 'brume.menu_position', 'shop.phone', 'shop.open'])
        ->and($page['values']['shop'])->toEqual(['phone' => '02-1234', 'open' => true]);
});

it('shows the config values in effect as placeholders and selects 依設定檔 when nothing is stored', function (string $locale, string $follow) {
    config(['brume.name' => 'FromConfig', 'brume.layout.accent' => '#123456', 'brume.layout.menu_position' => 'top']);
    $this->actingAs(brumeUser(), 'brume');
    $this->withCredentials()->withUnencryptedCookie('brume_locale', $locale);

    $page = settingsPage();
    $fields = settingsFields($page['form']['nodes']);

    expect($fields['brume.name']['placeholder'])->toBe('FromConfig')
        ->and($fields['brume.accent']['placeholder'])->toBe('#123456')
        ->and($fields['brume.menu_position']['options'][0])->toBe(['value' => '', 'label' => $follow])
        // Nothing stored: no real value is prefilled (a first save would freeze it); null selects the '' choice.
        ->and($page['values']['brume'])->toEqual(['name' => null, 'logo' => null, 'accent' => null, 'menu_position' => null]);
})->with([
    ['zh_TW', '依設定檔（上方）'],
    ['zh_CN', '依配置文件（上方）'],
    ['en', 'Use config default (Top)'],
]);

it('shows the default accent as the placeholder when the config accent is not a hex colour', function () {
    config(['brume.layout.accent' => 'teal']);
    $this->actingAs(brumeUser(), 'brume');

    expect(settingsFields(settingsPage()['form']['nodes'])['brume.accent']['placeholder'])->toBe(Color::DEFAULT_ACCENT);
});

it('stores null for the 依設定檔 choice and a cleared name, so Branding follows the config again', function () {
    config(['brume.name' => 'FromConfig', 'brume.layout.menu_position' => 'side']);
    app(SettingsStore::class)->put(['brume.name' => 'Old', 'brume.menu_position' => 'top']);
    $this->actingAs(brumeUser(), 'brume');

    saveSettings(['brume' => ['name' => '', 'menu_position' => '']])->assertOk();

    expect(nextSettings())->toMatchArray(['brume.name' => null, 'brume.menu_position' => null])
        ->and(OperationLog::query()->sole()->changes)->toEqual([
            'brume.name' => ['old' => 'Old', 'new' => null],
            'brume.menu_position' => ['old' => 'top', 'new' => null],
        ]);
    $branding = new Branding;
    expect($branding->name())->toBe('FromConfig')
        ->and($branding->menuPosition())->toBe('side')
        ->and(settingsPage()['values']['brume']['menu_position'])->toBeNull();
});

it('emits a page envelope the v0 schema accepts: with submit for an editor, without submit or uploadUrl for a view-only user', function () {
    shopSettings();
    foreach ([[brumeUser(), true], [brumeUserWith(['brume.settings.view']), false]] as [$user, $editor]) {
        $this->actingAs($user, 'brume');
        $envelope = $this->get('/admin/auth/settings')->assertOk()->viewData('page')['props']['envelope'];

        expect(JsonSchema::errors(json_decode(json_encode($envelope)), 'PageEnvelope'))->toBe([])
            ->and(array_key_exists('submit', $envelope['page']))->toBe($editor)
            ->and(array_key_exists('uploadUrl', $envelope['page']))->toBe($editor)
            ->and($envelope['page'])->toHaveKey('after');
        if ($editor) {
            expect($envelope['page']['submit'])->toMatchArray(['method' => 'put', 'url' => '/admin/auth/settings']);
        }
    }
});

it('runs every settingsForm closure in order on each build', function () {
    $calls = 0;
    Brume::settingsForm(function (Form $form) use (&$calls) {
        $calls++;
        $form->section('一', fn (Form $form) => $form->text('a.one', 'A'));
    });
    Brume::settingsForm(fn (Form $form) => $form->section('二', fn (Form $form) => $form->text('b.two', 'B')));
    $this->actingAs(brumeUser(), 'brume');

    expect(array_column(settingsPage()['form']['nodes'], 'title'))->toBe(['後台', '一', '二']);
    settingsPage();
    expect($calls)->toBe(2);
});

it('saves the declared values, answers with the toast and a redirect back, and logs only the changes', function () {
    shopSettings();
    app(SettingsStore::class)->put(['brume.name' => 'Old', 'shop.phone' => '02-1234']);
    $this->actingAs($user = brumeUser(), 'brume');

    saveSettings([
        'brume' => ['name' => 'New', 'accent' => '#25A', 'menu_position' => 'top'],
        'shop' => ['phone' => '02-1234', 'open' => true],
    ])->assertOk()->assertExactJson([
        'id' => 'brume-settings',
        'feedback' => ['toast' => ['type' => 'success', 'message' => '設定已儲存'], 'redirect' => '/admin/auth/settings'],
        'urls' => ['edit' => '/admin/auth/settings'],
    ]);

    $stored = nextSettings();
    expect($stored)->toMatchArray([
        'brume.name' => 'New',
        'brume.accent' => '#2255aa',
        'brume.menu_position' => 'top',
        'shop.phone' => '02-1234',
        'shop.open' => true,
    ]);

    $log = OperationLog::query()->sole();
    expect($log->event)->toBe('update')
        ->and($log->user_id)->toBe($user->id)
        ->and($log->resource)->toBe('brume.settings')
        ->and($log->permission)->toBe('brume.settings.update')
        ->and($log->record_key)->toBeNull()
        ->and($log->changes)->toEqual([
            'brume.name' => ['old' => 'Old', 'new' => 'New'],
            'brume.accent' => ['old' => null, 'new' => '#2255aa'],
            'brume.menu_position' => ['old' => null, 'new' => 'top'],
            'shop.open' => ['old' => null, 'new' => true],
        ]);
});

it('writes no log row when nothing changed', function () {
    app(SettingsStore::class)->put(['brume.name' => 'Same']);
    $this->actingAs(brumeUser(), 'brume');

    saveSettings(['brume' => ['name' => 'Same', 'accent' => null, 'menu_position' => null]])->assertOk();

    expect(OperationLog::query()->count())->toBe(0);
});

it('masks sensitive keys in the log', function () {
    Brume::settingsForm(fn (Form $form) => $form->section('API', function (Form $form) {
        $form->text('api.token', 'Token');
        $form->password('api.key', 'Key');
    }));
    $this->actingAs(brumeUser(), 'brume');

    saveSettings(['api' => ['token' => 'tok-1', 'key' => 'k-1']])->assertOk();

    expect(nextSettings())->toMatchArray(['api.token' => 'tok-1', 'api.key' => 'k-1'])
        ->and(OperationLog::query()->sole()->changes)->toEqual([
            'api.token' => ['old' => '***', 'new' => '***'],
            'api.key' => ['old' => '***', 'new' => '***'],
        ]);

    // An empty password field leaves the stored one alone.
    saveSettings(['api' => ['token' => 'tok-1', 'key' => '']])->assertOk();
    expect(nextSettings()['api.key'])->toBe('k-1');
});

it('refuses invalid values with 422 on the field path', function (array $brume, string $path) {
    $this->actingAs(brumeUser(), 'brume');

    saveSettings(['brume' => $brume])->assertStatus(422)->assertJsonValidationErrors([$path]);

    expect(Setting::query()->count())->toBe(0)->and(OperationLog::query()->count())->toBe(0);
})->with([
    'accent red' => [['accent' => 'red'], 'brume.accent'],
    'low-contrast accent' => [['accent' => '#ffff00'], 'brume.accent'],
    'menu position diagonal' => [['menu_position' => 'diagonal'], 'brume.menu_position'],
    'name of 61 characters' => [['name' => str_repeat('名', 61)], 'brume.name'],
]);

it('explains a low-contrast accent in every locale', function (string $locale, string $message) {
    $this->actingAs(brumeUser(), 'brume');
    $this->withCredentials()->withUnencryptedCookie('brume_locale', $locale);

    saveSettings(['brume' => ['accent' => '#ffff00']])->assertStatus(422)
        ->assertJsonPath('errors', ['brume.accent' => [$message]]);
})->with([
    ['zh_TW', '主色和白色文字的對比不足（至少要 4.5:1），請選一個更深的顏色。'],
    ['zh_CN', '主色和白色文字的对比度不足（至少要 4.5:1），请选择更深的颜色。'],
    ['en', 'The accent colour does not contrast enough with white text (at least 4.5:1). Choose a darker colour.'],
]);

it('writes only declared keys and keeps stored keys no section declares', function () {
    shopSettings();
    app(SettingsStore::class)->put(['legacy.flag' => 'kept']);
    $this->actingAs(brumeUser(), 'brume');

    saveSettings([
        'brume' => ['name' => 'X', 'foo' => 'forged'],
        'shop' => ['phone' => '1', 'secret' => 'forged'],
    ])->assertOk();

    $stored = nextSettings();
    expect($stored)->not->toHaveKeys(['brume.foo', 'shop.secret'])
        ->and($stored['legacy.flag'])->toBe('kept')
        ->and($stored['brume.name'])->toBe('X')
        ->and($stored['shop.phone'])->toBe('1');
});

it('shows a view-only user every field read only', function () {
    shopSettings();
    $this->actingAs(brumeUserWith(['brume.settings.view']), 'brume');

    $fields = settingsFields(settingsPage()['form']['nodes']);

    expect($fields)->toHaveCount(6)
        ->and(array_unique(array_column($fields, 'readOnly')))->toBe([true]);
});

it('lets a non-super user whose role holds view and update edit and save', function () {
    shopSettings();
    $this->actingAs(brumeUserWith(['brume.settings.view', 'brume.settings.update']), 'brume');

    $fields = settingsFields(settingsPage()['form']['nodes']);
    expect($fields)->toHaveCount(6)
        ->and(array_filter(array_column($fields, 'readOnly')))->toBe([]);

    saveSettings(['brume' => ['name' => 'Role'], 'shop' => ['phone' => '07-1']])->assertOk();

    expect(nextSettings())->toMatchArray(['brume.name' => 'Role', 'shop.phone' => '07-1']);
});

it('refuses a save and an upload without update', function () {
    Storage::fake('local');
    $this->actingAs(brumeUserWith(['brume.settings.view']), 'brume');
    // The real brume.logo field: it is declared, so only the missing ability refuses the upload.
    expect(settingsFields(settingsPage()['form']['nodes'])['brume.logo']['type'])->toBe('upload');

    saveSettings(['brume' => ['name' => 'X']])->assertForbidden();
    $this->post('/admin/auth/settings/upload', ['field' => 'brume.logo', 'file' => UploadedFile::fake()->image('a.png')], ['Accept' => 'application/json'])
        ->assertForbidden();

    expect(Setting::query()->count())->toBe(0)
        ->and(TempUpload::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses the page without view and leaves 設定 out of the menu', function () {
    $this->actingAs(brumeUserWith(['brume.users.view']), 'brume');

    $this->get('/admin/auth/settings')->assertForbidden();
    $titles = collect($this->get('/admin')->assertOk()->viewData('page')['props']['brume']['menu'])
        ->flatMap(fn (array $item) => [$item['title'], ...array_column($item['children'] ?? [], 'title')]);

    expect($titles)->not->toContain('設定')->and($titles)->toContain('管理員');
});

it('lists 設定 in the menu for a view-only user', function () {
    $this->actingAs(brumeUserWith(['brume.settings.view']), 'brume');

    $menu = $this->get('/admin')->assertOk()->viewData('page')['props']['brume']['menu'];
    $system = collect($menu)->firstWhere('title', '系統管理');

    expect(array_column($system['children'], 'title'))->toBe(['設定']);
});

it('registers the routes and the brume.settings permission with view and update only', function () {
    expect(route('brume.settings.edit', absolute: false))->toBe('/admin/auth/settings')
        ->and(route('brume.settings.update', absolute: false))->toBe('/admin/auth/settings')
        ->and(route('brume.settings.upload', absolute: false))->toBe('/admin/auth/settings/upload');

    $resource = Brume::permissions()->resource('brume.settings');
    expect($resource['label'])->toBe('設定')
        ->and(array_column($resource['abilities'], 'key'))->toBe(['view', 'update']);
});

it('refuses a developer key under brume.', function () {
    Brume::settingsForm(fn (Form $form) => $form->section('X', fn (Form $form) => $form->text('brume.x', 'X')));

    expect(thrownMessage(fn () => app(SettingsForm::class)->build(Request::create('/admin/auth/settings')), LogicException::class))
        ->toBe('設定鍵「brume.x」以 brume. 開頭，這是 Brume 內建設定保留的前綴，請換一個名稱。');
});

it('refuses a developer key named brume', function () {
    Brume::settingsForm(fn (Form $form) => $form->section('X', fn (Form $form) => $form->text('brume', 'X')));

    expect(thrownMessage(fn () => app(SettingsForm::class)->build(Request::create('/admin/auth/settings')), LogicException::class))
        ->toBe('設定鍵「brume」是 Brume 內建設定保留的名稱，請換一個名稱。');
});

it('appends 設定 under 系統管理 once on an install with a stored menu', function () {
    MenuItem::query()->where('target', 'brume.settings')->delete();
    $system = MenuItem::query()->where('type', 'group')->where('title', 'brume::menu.system')->sole();
    $before = MenuItem::query()->count();
    $migration = fn () => (require __DIR__.'/../../../database/migrations/2026_12_11_000002_append_settings_menu_item.php')->up();

    $migration();
    $migration();

    $item = MenuItem::query()->where('target', 'brume.settings')->sole();
    expect($item->type)->toBe('page')
        ->and($item->title)->toBe('brume::menu.settings')
        ->and($item->parent_id)->toBe($system->id)
        ->and(MenuItem::query()->count())->toBe($before + 1);
});

it('leaves an empty menu table alone', function () {
    MenuItem::query()->delete();

    (require __DIR__.'/../../../database/migrations/2026_12_11_000002_append_settings_menu_item.php')->up();

    expect(MenuItem::query()->count())->toBe(0);
});

/** The settings as the next request reads them. */
function nextSettings(): array
{
    app()->forgetScopedInstances();

    return app(SettingsStore::class)->all();
}
