<?php

use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Models\OperationLog;
use Brume\Models\Setting;
use Brume\Models\User;
use Brume\Settings\Branding;
use Brume\Settings\SettingsStore;
use Brume\Uploads\TempUpload;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    app()->setLocale('zh_TW');
    config(['brume.settings.cache_store' => 'array', 'brume.uploads.disk' => 'public']);
    Storage::fake('local');
    Storage::fake('public');
    // These saves commit for real: an old file is deleted only once the write commits, which RefreshDatabase's wrapping
    // transaction never does. afterEach removes the committed rows.
    $connection = DB::connection();
    $connection->rollBack();
    $connection->setTransactionManager(new DatabaseTransactionsManager);
    $this->actingAs(brumeUser(), 'brume');
});

afterEach(function () {
    Setting::query()->delete();
    OperationLog::query()->delete();
    TempUpload::query()->delete();
    User::query()->delete();
});

/** The temporary upload the settings form's file input sends. */
function settingsUpload(UploadedFile $file, string $field = 'brume.logo')
{
    return test()->post('/admin/auth/settings/upload', ['field' => $field, 'file' => $file], ['Accept' => 'application/json']);
}

/** The PUT the settings form page sends. */
function settingsSave(array $values)
{
    return test()->putJson('/admin/auth/settings', ['values' => $values]);
}

/** The stored brume.logo row's value, read from the DB. */
function storedLogo(): mixed
{
    return Setting::query()->find('brume.logo')?->value;
}

/** A logo already saved at brume/settings/old.png. */
function oldLogo(): string
{
    Storage::disk('public')->put('brume/settings/old.png', 'old');
    app(SettingsStore::class)->put(['brume.logo' => 'brume/settings/old.png']);

    return 'brume/settings/old.png';
}

it('declares the logo as a png/jpeg/webp image of at most 1 MB, after 後台名稱', function () {
    $fields = collect(test()->getJson('/admin/auth/settings', ['X-Brume-Form' => '1'])->assertOk()->json('page.form.nodes.0.children'))
        ->pluck('field')->keyBy('name');

    expect($fields->keys()->all())->toBe(['brume.name', 'brume.logo', 'brume.accent', 'brume.menu_position'])
        ->and($fields['brume.logo'])->toMatchArray([
            'type' => 'upload',
            'label' => 'Logo',
            'kind' => 'image',
            'multiple' => false,
            'accept' => ['image/png', 'image/jpeg', 'image/webp'],
            'maxSize' => 1024 * 1024,
        ]);
});

it('archives an uploaded png under brume/settings on the uploads disk, saves its path and claims the temporary upload', function () {
    $token = settingsUpload(UploadedFile::fake()->image('logo.png')->size(1024))->assertOk()->json('token');
    $temp = TempUpload::query()->sole();

    settingsSave(['brume' => ['logo' => ['token' => $token]]])->assertOk();

    $path = storedLogo();
    expect($path)->toStartWith('brume/settings/')->toEndWith('.png')
        ->and(TempUpload::query()->count())->toBe(0)
        ->and(OperationLog::query()->sole()->changes)->toEqual(['brume.logo' => ['old' => null, 'new' => $path]]);
    Storage::disk('public')->assertExists($path);
    Storage::disk('local')->assertMissing($temp->path);
});

it('keeps the logo when its path is sent back, deletes the old file on a replacement and on a clear', function () {
    $old = oldLogo();

    settingsSave(['brume' => ['logo' => ['path' => $old]]])->assertOk();
    Storage::disk('public')->assertExists($old);
    expect(storedLogo())->toBe($old);

    $token = settingsUpload(UploadedFile::fake()->image('new.webp'))->assertOk()->json('token');
    settingsSave(['brume' => ['logo' => ['token' => $token]]])->assertOk();
    $new = storedLogo();
    expect($new)->not->toBe($old)->toStartWith('brume/settings/');
    Storage::disk('public')->assertMissing($old)->assertExists($new);

    settingsSave(['brume' => ['logo' => null]])->assertOk();
    expect(Setting::query()->find('brume.logo'))->not->toBeNull()->and(storedLogo())->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('refuses an svg, a gif and a png over 1 MB', function (UploadedFile $file) {
    settingsUpload($file)->assertStatus(422)->assertJsonValidationErrors(['file']);

    expect(TempUpload::query()->count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'svg' => fn () => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>'),
    'gif' => fn () => UploadedFile::fake()->image('logo.gif'),
    'png over 1 MB' => fn () => UploadedFile::fake()->image('logo.png')->size(1025),
]);

it('shares the saved logo as app.logo', function () {
    $token = settingsUpload(UploadedFile::fake()->image('logo.png'))->assertOk()->json('token');
    settingsSave(['brume' => ['logo' => ['token' => $token]]])->assertOk();
    app()->forgetScopedInstances();

    $this->get('/admin')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('brume.app.logo', Storage::disk('public')->url(storedLogo())));
});

it('leaves the old logo and the new temporary upload when another field fails validation', function () {
    $old = oldLogo();
    $token = settingsUpload(UploadedFile::fake()->image('new.png'))->assertOk()->json('token');
    $temp = TempUpload::query()->sole();

    settingsSave(['brume' => ['logo' => ['token' => $token], 'accent' => 'red']])
        ->assertStatus(422)->assertJsonValidationErrors(['brume.accent']);

    expect(storedLogo())->toBe($old)
        ->and(Storage::disk('public')->allFiles())->toBe([$old])
        ->and(TempUpload::query()->sole()->token)->toBe($token)
        ->and(OperationLog::query()->count())->toBe(0);
    Storage::disk('local')->assertExists($temp->path);

    // The same upload still saves afterwards.
    settingsSave(['brume' => ['logo' => ['token' => $token]]])->assertOk();
    Storage::disk('public')->assertMissing($old);
});

it('rolls back the archived logo when a later upload field is refused', function () {
    Brume::settingsForm(fn (Form $form) => $form->section('商店', fn (Form $form) => $form->image('shop.banner', '橫幅')));
    $old = oldLogo();
    $token = settingsUpload(UploadedFile::fake()->image('new.png'))->assertOk()->json('token');
    $temp = TempUpload::query()->sole();

    settingsSave(['brume' => ['logo' => ['token' => $token]], 'shop' => ['banner' => ['token' => str_repeat('a', 40)]]])
        ->assertStatus(422)->assertJsonValidationErrors(['shop.banner']);

    expect(storedLogo())->toBe($old)
        ->and(Storage::disk('public')->allFiles())->toBe([$old])
        ->and(TempUpload::query()->sole()->token)->toBe($token);
    Storage::disk('local')->assertExists($temp->path);
});

it('archives developer upload fields too, single and multiple', function () {
    Brume::settingsForm(fn (Form $form) => $form->section('商店', function (Form $form) {
        $form->image('shop.banner', '橫幅');
        $form->multipleFile('shop.files', '檔案');
    }));
    $banner = settingsUpload(UploadedFile::fake()->image('banner.jpg'), 'shop.banner')->assertOk()->json('token');
    $file = settingsUpload(UploadedFile::fake()->createWithContent('a.txt', 'hello'), 'shop.files')->assertOk()->json('token');

    settingsSave(['shop' => ['banner' => ['token' => $banner], 'files' => [['token' => $file]]]])->assertOk();

    $stored = Setting::query()->whereIn('key', ['shop.banner', 'shop.files'])->pluck('value', 'key');
    expect($stored['shop.banner'])->toBeString()->toEndWith('.jpg')
        ->and($stored['shop.files'])->toHaveCount(1)
        ->and($stored['shop.files'][0])->toEndWith('.txt')
        ->and(TempUpload::query()->count())->toBe(0);
    Storage::disk('public')->assertExists([$stored['shop.banner'], $stored['shop.files'][0]]);

    // The page reads them back as stored uploads.
    app()->forgetScopedInstances();
    $values = test()->getJson('/admin/auth/settings', ['X-Brume-Form' => '1'])->assertOk()->json('page.values.shop');
    expect($values['banner']['path'])->toBe($stored['shop.banner'])
        ->and(array_column($values['files'], 'path'))->toBe($stored['shop.files']);
});

it('opens the page and clears a stored logo that is neither a path nor an upload value', function (mixed $bad) {
    Setting::query()->upsert([['key' => 'brume.logo', 'value' => json_encode($bad), 'updated_at' => now()]], ['key']);
    expect(storedLogo())->toBe($bad);

    expect($this->getJson('/admin/auth/settings', ['X-Brume-Form' => '1'])->assertOk()->json('page.values.brume.logo'))->toBeNull();

    settingsSave(['brume' => ['logo' => null]])->assertOk();
    expect(storedLogo())->toBeNull();
})->with([
    'int' => [123],
    'bool' => [true],
    'float' => [1.5],
]);

it('never publishes a raw private disk url for branding', function () {
    oldLogo();
    config(['brume.uploads.private_disks' => ['public']]);
    expect(app(Branding::class)->logoUrl())->toBeNull();
});
