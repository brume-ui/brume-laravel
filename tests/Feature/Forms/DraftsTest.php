<?php

use Brume\Form\Conditions;
use Brume\Form\Drafts;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Models\FormDraft;
use Brume\Models\User;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Brume\Uploads\TempUpload;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DrfRecord extends Model
{
    protected $table = 'draft_records';

    protected $guarded = [];

    protected $casts = ['gallery' => 'array', 'meta' => 'array', 'blocks' => 'array'];
}

class DrfResource extends Resource
{
    public static bool $steps = true;

    public static bool $drafts = true;

    public static bool $captcha = false;

    protected string $model = DrfRecord::class;

    protected string $name = '申請';

    protected function grid(Grid $grid): void
    {
        $grid->column('name')->primary();
    }

    protected function form(Form $form): void
    {
        if (self::$steps) {
            $form->steps(self::$drafts);
        }
        $form->section('基本', function (Form $f) {
            $f->select('kind', '類型')->options(['person' => '個人', 'company' => '企業'])->required();
            $f->text('name', '姓名');
            $f->password('pin', '密碼');
            $f->text('locked', '鎖定')->readOnly();
            $f->embeds('meta', '設定', function (Form $e) {
                $e->text('note', '備註');
                $e->password('secret', '密語');
            });
            if (self::$captcha) {
                $f->captcha();
            }
        });
        $form->section('公司', function (Form $f) {
            $f->text('company', '公司名稱');
        }, null, Conditions::eq(Conditions::root('kind'), 'company'));
        $form->section('附件', function (Form $f) {
            $f->image('photo', '照片');
            $f->multipleImage('gallery', '相簿');
            $f->repeater('blocks', '聯絡人', function (Form $row) {
                $row->text('name', '姓名');
                $row->password('pin', '密碼');
            });
        });
    }
}

/** A temporary upload row (and its file) owned by $user, as TempUploads::store() writes it. */
function drfUpload(User $user, ?DrfRecord $record = null, string $field = 'photo', ?CarbonInterface $expires = null): TempUpload
{
    $token = Str::random(40);
    Storage::disk('local')->put("brume-tmp/$token.png", 'png');

    return TempUpload::query()->create([
        'token' => $token, 'form' => 'brume.drf', 'field' => $field, 'row_context' => null,
        'user_id' => (string) $user->getKey(), 'guard' => 'brume', 'record' => $record === null ? null : (string) $record->getKey(),
        'disk' => 'local', 'path' => "brume-tmp/$token.png", 'original_name' => 'a.png', 'mime' => 'image/png', 'size' => 3,
        'expires_at' => $expires ?? now()->addHour(), 'created_at' => now(),
    ]);
}

function drfPage(string $url): array
{
    return test()->getJson($url, ['X-Brume-Form' => '1'])->assertOk()->json('page');
}

beforeEach(function () {
    DrfResource::$steps = true;
    DrfResource::$drafts = true;
    DrfResource::$captcha = false;
    Storage::fake('local');
    $this->user = brumeUser();
    $this->actingAs($this->user, 'brume');
    Route::prefix('admin')->name('brume.')->middleware(['web', 'brume.auth', HandleBrumeRequests::class])->group(fn () => Route::brumeResource('drf', DrfResource::class));
    Route::getRoutes()->refreshNameLookups();
});

it('saves a draft and hands it back on the create page', function () {
    expect(drfPage('/admin/drf/create'))->toHaveKey('draft', null)->toHaveKey('draftUrl', '/admin/drf/_brume/draft');

    $response = $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => '林小姐']])->assertOk();
    $savedAt = $response->json('savedAt');
    expect($savedAt)->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and(JsonSchema::errors($response->json(), 'DraftSaveResponse'))->toBe([]);

    $draft = drfPage('/admin/drf/create')['draft'];
    expect($draft)->toBe([
        'step' => 'section-1',
        'values' => ['kind' => 'person', 'name' => '林小姐'],
        'savedAt' => $savedAt,
        'recordChangedSince' => false,
        'uploads' => [],
    ]);
    // Empty maps are JSON objects, as FormDraft requires.
    $raw = $this->getJson('/admin/drf/create', ['X-Brume-Form' => '1'])->getContent();
    expect($raw)->toContain('"uploads":{}')
        ->and(JsonSchema::errors(json_decode($raw)->page->draft, 'FormDraft'))->toBe([]);
});

it('keys edit drafts by record and flags a record changed since', function () {
    $record = DrfRecord::create(['kind' => 'person', 'name' => '原本']);
    $other = DrfRecord::create(['kind' => 'person', 'name' => '另一筆']);
    $this->travel(1)->minutes();
    $this->putJson("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => '改過']])->assertOk();

    expect(drfPage("/admin/drf/{$record->id}/edit"))->toHaveKey('draftUrl', "/admin/drf/{$record->id}/_brume/draft")
        ->and(drfPage("/admin/drf/{$record->id}/edit")['draft'])->toMatchArray(['values' => ['kind' => 'person', 'name' => '改過'], 'recordChangedSince' => false])
        ->and(drfPage("/admin/drf/{$other->id}/edit")['draft'])->toBeNull()
        ->and(drfPage('/admin/drf/create')['draft'])->toBeNull();
    expect(FormDraft::query()->sole()->record_key)->toBe((string) $record->id);

    $this->travel(1)->minutes();
    $record->update(['name' => '別人改了']);
    expect(drfPage("/admin/drf/{$record->id}/edit")['draft']['recordChangedSince'])->toBeTrue();
});

it('never stores password fields or the captcha answer', function () {
    DrfResource::$captcha = true;
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => [
        'kind' => 'person', 'pin' => 'p1', '__captcha__' => 'abcd',
        'meta' => ['note' => '備註', 'secret' => 's1'],
        'blocks' => [['_brume' => ['key' => 'a'], 'name' => '王先生', 'pin' => 'p2']],
    ]])->assertOk();

    // toEqual, not toBe: a MySQL json column returns object keys in its own order.
    expect(FormDraft::query()->sole()->values)->toEqual([
        'kind' => 'person',
        'meta' => ['note' => '備註'],
        'blocks' => [['_brume' => ['key' => 'a'], 'name' => '王先生']],
    ]);
});

it('drops undeclared and non editable keys', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'hacker' => 'x', 'locked' => 'y', 'name' => '林']])->assertOk();

    expect(FormDraft::query()->sole()->values)->toEqual(['kind' => 'person', 'name' => '林']);
});

it('refuses a draft over the size limit', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => str_repeat('a', 1048576)]])
        ->assertUnprocessable()
        ->assertJsonPath('errors._draft.0', '草稿太大（超過 1 MB），無法儲存。');
    expect(FormDraft::query()->count())->toBe(0);

    config(['brume.form_drafts.max_bytes' => 30]);
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => str_repeat('a', 20)]])
        ->assertUnprocessable()->assertJsonPath('errors._draft.0', '草稿太大（超過 30 B），無法儲存。');

    config(['brume.form_drafts.max_bytes' => 1536]);
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => str_repeat('a', 2000)]])
        ->assertUnprocessable()->assertJsonPath('errors._draft.0', '草稿太大（超過 1.5 KB），無法儲存。');
});

it('states the configured draft size limit in human units', function () {
    expect(array_map(fn (int $bytes) => Drafts::humanSize($bytes), [1048576, 1536, 512000, 2621440, 1258291, 30, 1024, 1023]))
        ->toBe(['1 MB', '1.5 KB', '500 KB', '2.5 MB', '1.2 MB', '30 B', '1 KB', '1023 B']);
});

it('refuses an unknown, hidden or missing step', function () {
    foreach ([['nope', ['kind' => 'company']], ['section-2', ['kind' => 'person']], [null, ['kind' => 'person']]] as [$step, $values]) {
        $this->putJson('/admin/drf/_brume/draft', array_filter(['step' => $step, 'values' => $values]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.step.0', '找不到這個步驟。');
    }
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-2', 'values' => ['kind' => 'company', 'company' => '晨霧']])->assertOk();
    expect(FormDraft::query()->count())->toBe(1);
});

it('keeps the user own upload tokens and extends them, dropping anyone else', function () {
    $this->freezeSecond(); // expiry assertions compare to the second
    $mine = drfUpload($this->user);
    $mineToo = drfUpload($this->user, field: 'gallery');
    $farOff = drfUpload($this->user, field: 'gallery', expires: now()->addDays(90));
    $theirs = drfUpload(brumeUser(['username' => 'other']), field: 'gallery');
    $theirsExpires = $theirs->expires_at->toDateTimeString();

    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-3', 'values' => ['kind' => 'person',
        'photo' => ['token' => $mine->token],
        'gallery' => [['token' => $theirs->token], ['token' => $mineToo->token], ['path' => 'brume/drf/old.png', 'url' => '/storage/old.png'], ['token' => $farOff->token]],
    ]])->assertOk();

    expect(FormDraft::query()->sole()->values)->toEqual(['kind' => 'person',
        'photo' => ['token' => $mine->token],
        'gallery' => [['token' => $mineToo->token], ['path' => 'brume/drf/old.png', 'url' => '/storage/old.png'], ['token' => $farOff->token]],
    ]);
    $target = now()->addDays(30)->toDateTimeString();
    expect($mine->fresh()->expires_at->toDateTimeString())->toBe($target)
        ->and($mineToo->fresh()->expires_at->toDateTimeString())->toBe($target)
        ->and($farOff->fresh()->expires_at->toDateTimeString())->toBe(now()->addDays(90)->toDateTimeString())
        ->and($theirs->fresh()->expires_at->toDateTimeString())->toBe($theirsExpires);

    $draft = drfPage('/admin/drf/create')['draft'];
    expect(array_keys($draft['uploads']))->toBe(['photo', 'gallery.0', 'gallery.2'])
        ->and($draft['uploads']['photo'])->toMatchArray(['token' => $mine->token, 'name' => 'a.png', 'size' => 3, 'mime' => 'image/png'])
        ->and($draft['uploads']['photo']['expiresAt'])->toBeString()
        ->and($draft['uploads']['photo']['previewUrl'])->toBeString();
    $raw = json_decode($this->getJson('/admin/drf/create', ['X-Brume-Form' => '1'])->getContent());
    expect(JsonSchema::errors($raw->page->draft, 'FormDraft'))->toBe([]);
});

it('matches an edit draft upload by record', function () {
    $record = DrfRecord::create(['kind' => 'person']);
    $createToken = drfUpload($this->user);
    $recordToken = drfUpload($this->user, $record);

    $this->putJson("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-3', 'values' => ['kind' => 'person', 'gallery' => [['token' => $createToken->token], ['token' => $recordToken->token]]]])->assertOk();

    expect(FormDraft::query()->sole()->values['gallery'])->toBe([['token' => $recordToken->token]])
        ->and($createToken->fresh()->expires_at->lt(now()->addDay()))->toBeTrue();
});

it('drops a dead token from the page props', function () {
    $gone = drfUpload($this->user);
    $expired = drfUpload($this->user, field: 'gallery');
    $alive = drfUpload($this->user, field: 'gallery');
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-3', 'values' => ['kind' => 'person', 'photo' => ['token' => $gone->token], 'gallery' => [['token' => $expired->token], ['token' => $alive->token]]]])->assertOk();
    $gone->delete();
    $expired->update(['expires_at' => now()->subMinute()]);

    $draft = drfPage('/admin/drf/create')['draft'];
    expect($draft['values'])->toBe(['kind' => 'person', 'gallery' => [['token' => $alive->token]]])
        ->and(array_keys($draft['uploads']))->toBe(['gallery.0']);
});

it('upserts one row per user, form and record', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => '第一次']])->assertOk();
    $this->travel(1)->minutes();
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-3', 'values' => ['kind' => 'person', 'name' => '第二次']])->assertOk();

    $row = FormDraft::query()->sole();
    expect($row->values)->toEqual(['kind' => 'person', 'name' => '第二次'])->and($row->step)->toBe('section-3')
        ->and($row->updated_at->gt($row->created_at))->toBeTrue();
});

it('never reads, overwrites or deletes another user draft', function () {
    $other = brumeUser(['username' => 'other']);
    $this->actingAs($other, 'brume');
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => '別人的']])->assertOk();

    $this->actingAs($this->user, 'brume');
    expect(drfPage('/admin/drf/create')['draft'])->toBeNull();
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => '我的']])->assertOk();
    $this->deleteJson('/admin/drf/_brume/draft')->assertNoContent();

    expect(FormDraft::query()->sole()->user_id)->toBe((string) $other->id)
        ->and(FormDraft::query()->sole()->values['name'])->toBe('別人的');
});

it('discards a draft', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    $this->deleteJson('/admin/drf/_brume/draft')->assertNoContent();
    expect(FormDraft::query()->count())->toBe(0);
    $this->deleteJson('/admin/drf/_brume/draft')->assertNoContent();
});

it('deletes the draft after a successful save and keeps it after a failed one', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person', 'name' => '林']])->assertOk();
    $this->postJson('/admin/drf', ['values' => ['name' => '林']])->assertUnprocessable();
    expect(FormDraft::query()->count())->toBe(1);
    $this->postJson('/admin/drf', ['values' => ['kind' => 'person', 'name' => '林']])->assertOk();
    expect(FormDraft::query()->count())->toBe(0);

    $record = DrfRecord::create(['kind' => 'person']);
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    $this->putJson("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    $this->putJson("/admin/drf/{$record->id}", ['values' => ['kind' => 'company']])->assertOk();
    expect(FormDraft::query()->sole()->record_key)->toBe('');
});

it('prunes drafts past retention in brume:uploads:clean', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    $record = DrfRecord::create(['kind' => 'person']);
    $this->putJson("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    FormDraft::query()->where('record_key', '')->update(['updated_at' => now()->subDays(31)]);

    $this->artisan('brume:uploads:clean')->assertExitCode(0);

    expect(FormDraft::query()->sole()->record_key)->toBe((string) $record->id);
});

it('keeps an old temp file whose row a draft extended', function () {
    $upload = drfUpload($this->user);
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-3', 'values' => ['kind' => 'person', 'photo' => ['token' => $upload->token]]])->assertOk();
    touch(Storage::disk('local')->path($upload->path), now()->subDays(2)->timestamp);
    $this->travel(2)->days();

    $this->artisan('brume:uploads:clean')->assertExitCode(0);

    expect(Storage::disk('local')->exists($upload->path))->toBeTrue()
        ->and($upload->fresh())->not->toBeNull();
});

it('writes no operation log row', function () {
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    $this->deleteJson('/admin/drf/_brume/draft')->assertNoContent();
    expect(DB::table('brume_operation_logs')->count())->toBe(0);
});

it('answers 404 and emits no draft when drafts are off', function () {
    foreach ([fn () => DrfResource::$drafts = false, fn () => DrfResource::$steps = false] as $off) {
        $off();
        $record = DrfRecord::create(['kind' => 'person']);
        $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertNotFound();
        $this->deleteJson('/admin/drf/_brume/draft')->assertNotFound();
        $this->putJson("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertNotFound();
        $this->delete("/admin/drf/{$record->id}/_brume/draft")->assertNotFound()->assertHeader('Content-Type', 'application/json');
        foreach (['/admin/drf/create', "/admin/drf/{$record->id}/edit"] as $url) {
            expect(drfPage($url))->not->toHaveKey('draftUrl')->not->toHaveKey('draft');
        }
    }
    expect(FormDraft::query()->count())->toBe(0);
});

it('maps permissions like the upload routes', function () {
    $this->app['auth']->guard('brume')->logout();
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => []])->assertUnauthorized();

    $record = DrfRecord::create(['kind' => 'person']);
    $this->actingAs(brumeUserWith(['drf.view', 'drf.create']), 'brume');
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
    $this->put("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertForbidden()->assertHeader('Content-Type', 'application/json');
    $this->deleteJson("/admin/drf/{$record->id}/_brume/draft")->assertForbidden();

    $this->actingAs(brumeUserWith(['drf.view']), 'brume');
    $this->putJson('/admin/drf/_brume/draft', ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertForbidden();
    $this->deleteJson('/admin/drf/_brume/draft')->assertForbidden();

    $this->actingAs(brumeUserWith(['drf.view', 'drf.update']), 'brume');
    $this->putJson("/admin/drf/{$record->id}/_brume/draft", ['step' => 'section-1', 'values' => ['kind' => 'person']])->assertOk();
});

it('is throttled and flagged as a draft route', function () {
    foreach (['draft-save' => 'PUT', 'draft-discard' => 'DELETE', 'record-draft-save' => 'PUT', 'record-draft-discard' => 'DELETE'] as $key => $method) {
        $route = Route::getRoutes()->getByName("brume.drf.$key");
        expect($route->gatherMiddleware())->toContain('throttle:120,1')
            ->and($route->methods())->toContain($method)
            ->and($route->getAction('brume_resource_draft'))->toBeTrue()
            ->and($route->getAction('brume_resource_step'))->toBeFalse()
            ->and($route->getAction('brume_resource_upload'))->toBeFalse();
    }
    expect(Route::getRoutes()->getByName('brume.drf.draft-save')->uri())->toBe('admin/drf/_brume/draft')
        ->and(Route::getRoutes()->getByName('brume.drf.record-draft-discard')->uri())->toBe('admin/drf/{_brume_record}/_brume/draft')
        ->and(Route::getRoutes()->getByName('brume.drf.store')->getAction('brume_resource_draft'))->toBeFalse();
});
