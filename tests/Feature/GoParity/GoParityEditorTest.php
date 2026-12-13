<?php

use Brume\Form\Fields\Captcha;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Golden envelopes and validation answers for brume-go's G4b parity test (brume-go
// dbtest/parity_editors_test.go): one Resource declaring a rich text editor, a markdown editor with
// images, two maps and a captcha over one fixed row, time frozen, each variant written to
// tests/fixtures/go-parity/<variant>.json. Regenerate by running this file; brume-go copies the JSON
// into testdata/laravel/.

class GoParityEditor extends Model
{
    protected $table = 'parity_editors';

    protected $guarded = [];
}

class GoParityEditorResource extends Resource
{
    protected string $model = GoParityEditor::class;

    protected string $name = '編輯器';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('name', '名稱')->required();
        $form->editor('body', '內容')->required();
        $form->markdown('notes', '備註')->images()->maxLength(500);
        $form->map('place', '位置', 'place_lat', 'place_lng');
        // A required map without search: "both blank" is its required error.
        $form->map('pickup', '取貨點', 'pickup_lat', 'pickup_lng')->required()->withoutSearch();
        $form->captcha();
    }
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');
    config(['captcha.disable' => false]);
    Captcha::$availability = null;

    // place is two string columns, so `stored` shows the canonical text Map::format writes;
    // pickup is two decimals, so hydration formats a stored number.
    Schema::create('parity_editors', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->text('body')->nullable();
        $table->text('notes')->nullable();
        $table->string('place_lat')->nullable();
        $table->string('place_lng')->nullable();
        $table->decimal('pickup_lat', 10, 7)->nullable();
        $table->decimal('pickup_lng', 10, 7)->nullable();
        $table->timestamps();
    });
    DB::table('parity_editors')->insert([
        'name' => 'Alpha', 'body' => '<p>Hello <strong>world</strong></p>', 'notes' => "a\nb",
        'place_lat' => '25.0339', 'place_lng' => '121.5645', 'pickup_lat' => 25.0478, 'pickup_lng' => 121.517,
        'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
    ]);

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeResource('parity-editors', GoParityEditorResource::class)->names('brume.parity-editors');
        });
    Route::getRoutes()->refreshNameLookups();
});

function goParityEditorWrite(string $variant, mixed $data): void
{
    $dir = dirname(__DIR__, 2).'/fixtures/go-parity';
    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    file_put_contents(
        "{$dir}/{$variant}.json",
        json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n",
    );
}

/** What Brume's captcha route leaves in the session after mews drew an image reading $text. */
function goParityEditorCaptcha(string $text): void
{
    $key = Crypt::encrypt(Hash::make($text));
    session()->put('captcha', ['sensitive' => false, 'key' => $key, 'encrypt' => true]);
    Cache::put('captcha_'.md5($key), $text, 60);
    session()->put(Captcha::SESSION_KEY, ['config' => 'default', 'key' => $key]);
}

it('writes the Go editor parity envelope', function (string $variant, string $uri) {
    $this->actingAs(brumeUser(), 'brume');

    $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
    goParityEditorWrite($variant, $envelope);
})->with([
    'form-editors-create' => ['form-editors-create', '/admin/parity-editors/create'],
    'form-editors-edit' => ['form-editors-edit', '/admin/parity-editors/1/edit'],
]);

// Each case issues a captcha image reading 7777, then PUTs row 1's complete form values (as the
// edit dialog serves them) plus `__captcha__: "7777"`, with only the named values replaced (null
// removes a value), in order. It records the status, the errors and row 1 afterwards. Cases that
// pass are written, so later cases start from what they stored.
it('writes the Go editor validation answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $base = json_decode($this->getJson('/admin/parity-editors/1/edit', ['X-Brume-Form' => '1'])->assertOk()->getContent())->page->values;
    $base->__captcha__ = '7777';
    $big = '<p>'.str_repeat('a', 300001 - 7).'</p>';

    $cases = [
        'complete' => [],
        // rich text
        'rich text empty when required' => ['body' => '<p>&nbsp;</p>'],
        'rich text over max bytes' => ['body' => $big],
        // markdown
        'markdown over max length' => ['notes' => str_repeat('m', 501)],
        'markdown CRLF saved as LF' => ['notes' => "ab\r\ncd"],
        // map
        'map latitude only' => ['place' => (object) ['lat' => '25.1']],
        'map latitude out of range' => ['place' => (object) ['lat' => '91', 'lng' => '0']],
        'map eight decimals' => ['place' => (object) ['lat' => '1.12345678', 'lng' => '0']],
        'map numbers' => ['place' => (object) ['lat' => 1, 'lng' => 2]],
        'map list' => ['place' => ['1', '2']],
        'map unknown key' => ['place' => (object) ['x' => '1']],
        'map required both blank' => ['pickup' => (object) ['lat' => '', 'lng' => '']],
        'map not required both blank saves nulls' => ['place' => (object) ['lat' => '', 'lng' => '']],
        'map canonical text' => ['place' => (object) ['lat' => '+025.033900', 'lng' => '121.5645']],
        'map minus zero' => ['place' => (object) ['lat' => '-0', 'lng' => '-0.0']],
        // captcha
        'captcha wrong' => ['__captcha__' => 'nope'],
        'captcha missing with an invalid map' => ['__captcha__' => null, 'place' => (object) ['lat' => '91', 'lng' => '0']],
    ];

    $answers = [];
    foreach ($cases as $label => $overrides) {
        $payload = clone $base;
        foreach ($overrides as $name => $value) {
            if ($value === null) {
                unset($payload->{$name});
            } else {
                $payload->{$name} = $value;
            }
        }
        goParityEditorCaptcha('7777');
        $response = $this->call('PUT', '/admin/parity-editors/1', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['values' => $payload]));
        $answers[] = [
            'label' => $label,
            'payload' => $payload,
            'status' => $response->getStatusCode(),
            'errors' => $response->getStatusCode() === 422 ? json_decode($response->getContent())->errors : null,
            'stored' => DB::table('parity_editors')->where('id', 1)
                ->selectRaw('name, body, notes, place_lat, place_lng, CAST(pickup_lat AS TEXT) AS pickup_lat, CAST(pickup_lng AS TEXT) AS pickup_lng')->first(),
        ];
    }
    goParityEditorWrite('validate-editors', $answers);
    expect(array_column($answers, 'status'))->each->toBeIn([200, 422]);
});
