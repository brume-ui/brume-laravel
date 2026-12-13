<?php

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Options\OptionSource;
use Brume\Resource\Resource;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

// Golden envelopes and validation answers for brume-go's G4a field parity test (brume-go
// dbtest/parity_fields_test.go): one Resource declaring every G4a field type over fixed rows, time
// frozen, each variant written to tests/fixtures/go-parity/<variant>.json. Regenerate by running this
// file; brume-go copies the JSON into testdata/laravel/.

class GoParityFormField extends Model
{
    protected $table = 'parity_form_fields';

    protected $guarded = [];

    protected $casts = [
        'birth_month' => 'integer',
        'founded_year' => 'integer',
        'volume' => 'integer',
        'has_gift' => 'boolean',
        'specs' => 'array',
        'selling_points' => 'array',
        'notes' => 'array',
        'badges' => 'array',
        'gallery' => 'array',
        'documents' => 'array',
    ];
}

class GoParityFieldResource extends Resource
{
    protected string $model = GoParityFormField::class;

    protected string $name = '欄位';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary()->hideable(false);
    }

    // Row 2 may be listed but not edited: its row has no edit link and the list no editUrl template.
    protected function editableRows(Request $request): ?Closure
    {
        return fn (GoParityFormField $field) => $field->getKey() !== 2;
    }

    protected function form(Form $form): void
    {
        $form->section('文字', function (Form $form) {
            $form->text('name', '名稱')->required()->maxLength(50);
            $form->color('accent', '強調色')->alpha()->swatches(['F00', '#00ff00']);
            $form->color('plain_color', '底色');
            $form->tel('phone', '電話');
            $form->mobile('mobile', '手機');
            $form->ip('server_ip', '伺服器 IP');
            $form->ip('ipv4', 'IPv4')->v4();
            $form->icon('icon', '圖示');
            $form->icon('icon2', '精選圖示')->icons(['home', 'coffee']);
            $form->autocomplete('brand', '品牌')->options(['Acme', 'Brume'])->maxLength(100);
        });
        $form->section('數值與時間', function (Form $form) {
            $form->month('birth_month', '生日月份');
            $form->year('founded_year', '創立年份');
            $form->timezone('timezone', '時區');
            $form->rate('discount_rate', '折扣率')->decimals(2)->min(0)->max(100);
            $form->slider('volume', '音量')->min(0)->max(100)->step(5);
            $form->time('reminder_at', '提醒時間');
            $form->time('alarm_at', '鬧鐘')->seconds();
            $form->range('weight', '重量範圍', 'weight_min', 'weight_max')->decimals(2);
            $form->timeRange('business_hours', '營業時間', 'opens_at', 'closes_at');
            $form->datetimeRange('event_period', '活動期間', 'event_starts_at', 'event_ends_at');
        });
        $form->section('結構與條件', function (Form $form) {
            $form->keyValue('specs', '規格')->keyLabel('項目')->valueLabel('內容')->max(20);
            $form->list('selling_points', '賣點')->max(6)->maxLength(40);
            $form->list('notes', '備忘')->sortable(false);
            $form->listbox('badges', '標章')->options(['new' => '新品', 'hot' => '熱賣', 'sale' => '特價'])->max(2);
            $form->select('shipping_method', '運送方式')->options(['home' => '宅配', 'store' => '超商取貨'])
                ->when('home', fn (Form $form) => $form->select('delivery_slot', '配送時段')->options(['am' => '上午', 'pm' => '下午'])->required())
                ->when('store', fn (Form $form) => $form->text('store_name', '門市名稱')->required()->maxLength(30));
            $form->switch('has_gift', '附贈品')->default(false);
            $form->text('gift_note', '贈品備註')->maxLength(100)->enableWhen(Conditions::eq(Conditions::root('has_gift'), true));
            $form->block('補充', fn (Form $form) => $form->text('memo', '備註'));
            $form->html('<p>請參考<strong>說明</strong></p>', '說明');
            $form->button('查看列表', '/admin/parity-form-fields')->newTab()->secondary();
            $form->button('同名項目', fn (?GoParityFormField $field) => $field === null ? '/admin/parity-form-fields' : '/admin/parity-form-fields?q='.$field->name);
        });
        $form->section('媒體', function (Form $form) {
            $form->multipleImage('gallery', '相簿')->sortable()->max(6)->extra(fn (Form $form) => $form->url('link', '連結'));
            $form->multipleFile('documents', '文件')->sortable(false);
        });
    }
}

class GoParityChain extends Model
{
    protected $table = 'parity_chains';

    protected $guarded = [];

    protected $casts = ['x' => 'boolean'];
}

class GoParityCustomer extends Model
{
    protected $table = 'parity_customers';

    protected $guarded = [];
}

// Conditions behind conditions, saved with partial payloads: c is shown by x and shows note; the
// remote customer_id is shown while c is empty; kind (required) is shown by x and shows tax. tax
// has no required rule: the second pass validates the first one's values, where a hidden kind is
// never sent, so it always fails open there.
class GoParityChainResource extends Resource
{
    protected string $model = GoParityChain::class;

    protected string $name = '條件';

    protected function grid(Grid $grid): void
    {
        $grid->column('name', '名稱')->primary();
    }

    protected function form(Form $form): void
    {
        $form->text('name', '名稱')->required();
        $form->switch('x', '開關')->default(false);
        $form->select('c', '類別')->options(['a' => '甲', 'b' => '乙'])->showWhen(Conditions::eq(Conditions::root('x'), true));
        $form->text('note', '備註')->required()->showWhen(Conditions::eq(Conditions::root('c'), 'b'));
        $form->select('customer_id', '客戶')->remote(OptionSource::make(GoParityCustomer::class)->label('name'))
            ->showWhen(Conditions::empty(Conditions::root('c')));
        $form->select('kind', '種類')->required()->options(['p' => '個人', 'q' => '公司'])->showWhen(Conditions::eq(Conditions::root('x'), true));
        $form->text('tax', '統編')->maxLength(3)->showWhen(Conditions::eq(Conditions::root('kind'), 'q'));
    }
}

beforeEach(function () {
    $this->travelTo('2026-12-01 10:00:00');

    Schema::create('parity_form_fields', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('accent')->nullable();
        $table->string('plain_color')->nullable();
        $table->string('phone')->nullable();
        $table->string('mobile')->nullable();
        $table->string('server_ip')->nullable();
        $table->string('ipv4')->nullable();
        $table->string('icon')->nullable();
        $table->string('icon2')->nullable();
        $table->string('brand')->nullable();
        $table->integer('birth_month')->nullable();
        $table->integer('founded_year')->nullable();
        $table->string('timezone')->nullable();
        $table->string('discount_rate')->nullable();
        $table->integer('volume')->nullable();
        $table->string('reminder_at')->nullable();
        $table->string('alarm_at')->nullable();
        $table->string('weight_min')->nullable();
        $table->string('weight_max')->nullable();
        $table->string('opens_at')->nullable();
        $table->string('closes_at')->nullable();
        $table->string('event_starts_at')->nullable();
        $table->string('event_ends_at')->nullable();
        $table->text('specs')->nullable();
        $table->text('selling_points')->nullable();
        $table->text('notes')->nullable();
        $table->text('badges')->nullable();
        $table->string('shipping_method')->nullable();
        $table->string('delivery_slot')->nullable();
        $table->string('store_name')->nullable();
        $table->boolean('has_gift')->default(false);
        $table->string('gift_note')->nullable();
        $table->string('memo')->nullable();
        $table->text('gallery')->nullable();
        $table->text('documents')->nullable();
        $table->timestamps();
    });

    // Row 1 holds the stored values hydration must keep: a time with seconds on a field without
    // them, an unknown icon, keyValue keys "__proto__" and "1" in that order, month 3, range 1.5 / 3.
    DB::table('parity_form_fields')->insert([
        'name' => 'Alpha', 'accent' => '#aabbccdd', 'plain_color' => null, 'phone' => '02-2345-6789#123',
        'mobile' => '0912345678', 'server_ip' => '2001:db8::8a2e:370:7334', 'ipv4' => '10.0.0.1',
        'icon' => 'zzz-not-real', 'icon2' => 'home', 'brand' => 'Acme', 'birth_month' => 3, 'founded_year' => 1999,
        'timezone' => 'Asia/Tokyo', 'discount_rate' => '12.50', 'volume' => 20, 'reminder_at' => '09:05:30',
        'alarm_at' => '07:45:00', 'weight_min' => '1.5', 'weight_max' => '3', 'opens_at' => '22:00:00',
        'closes_at' => '06:00:00', 'event_starts_at' => '2026-12-10 09:00:00', 'event_ends_at' => '2026-12-12 18:00:00',
        'specs' => '{"__proto__":"x","1":"one"}', 'selling_points' => '["輕量","防潑水"]', 'notes' => null,
        'badges' => '["new","hot"]', 'shipping_method' => 'store', 'delivery_slot' => null, 'store_name' => '台北店',
        'has_gift' => false, 'gift_note' => 'stale', 'memo' => 'm',
        'gallery' => '[{"path":"brume/parity/g1.jpg","extra":{"link":"https://example.com/1"}},{"path":"brume/parity/g2.jpg","extra":{}}]',
        'documents' => '["brume/parity/doc1.pdf"]',
        'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
    ]);
    DB::table('parity_form_fields')->insert([
        'name' => 'Beta', 'has_gift' => false, 'created_at' => '2026-11-02 10:00:00', 'updated_at' => '2026-11-02 10:00:00',
    ]);

    Schema::create('parity_customers', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    DB::table('parity_customers')->insert([['name' => 'Ann'], ['name' => 'Bob']]);
    Schema::create('parity_chains', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->boolean('x')->default(false);
        $table->string('c')->nullable();
        $table->string('note')->nullable();
        $table->string('customer_id')->nullable();
        $table->string('kind')->nullable();
        $table->string('tax')->nullable();
        $table->timestamps();
    });
    DB::table('parity_chains')->insert([
        'name' => 'Alpha', 'x' => false, 'c' => 'b', 'note' => 'n', 'customer_id' => '1', 'kind' => 'p', 'tax' => null,
        'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
    ]);

    Route::prefix('admin')
        ->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])
        ->group(function () {
            Route::brumeResource('parity-form-fields', GoParityFieldResource::class)->names('brume.parity-form-fields');
            Route::brumeResource('parity-chains', GoParityChainResource::class)->names('brume.parity-chains');
        });
    Route::getRoutes()->refreshNameLookups();
});

function goParityFieldWrite(string $variant, mixed $data): void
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

it('writes the Go field parity envelope', function (string $variant, string $uri) {
    $this->actingAs(brumeUser(), 'brume');

    $envelope = $this->get($uri)->assertOk()->viewData('page')['props']['envelope'];

    expect(JsonSchema::errors($envelope, 'PageEnvelope'))->toBe([]);
    goParityFieldWrite($variant, $envelope);
})->with([
    'form-fields-index' => ['form-fields-index', '/admin/parity-form-fields'],
    'form-fields-create' => ['form-fields-create', '/admin/parity-form-fields/create'],
    'form-fields-edit' => ['form-fields-edit', '/admin/parity-form-fields/1/edit'],
]);

// Each case PUTs row 1's complete form values (as the edit dialog serves them) with only the named
// values replaced, in order, and records the status and the errors. Cases that pass are written, as
// in the browser; every later case still starts from the first values.
it('writes the Go field validation answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $base = json_decode($this->getJson('/admin/parity-form-fields/1/edit', ['X-Brume-Form' => '1'])->assertOk()->getContent())->page->values;
    $gallery = fn (mixed $extra) => [(object) ['path' => $base->gallery[0]->path, 'url' => $base->gallery[0]->url, 'extra' => $extra]];
    $long = str_repeat('字', 101);

    $cases = [
        'complete' => [],
        // ip, color, tel, mobile, icon, autocomplete
        'ip' => ['server_ip' => '256.1.1.1'],
        'ip with a port' => ['server_ip' => '10.0.0.1:80'],
        'ip leading zero' => ['server_ip' => '010.0.0.1'],
        'ip zone id' => ['server_ip' => 'fe80::1%eth0'],
        'ip brackets' => ['server_ip' => '[::1]'],
        'ip cidr' => ['server_ip' => '10.0.0.0/8'],
        'ip mapped v4' => ['server_ip' => '::ffff:1.2.3.4'],
        'ipv4 only' => ['ipv4' => '::1'],
        'colour' => ['accent' => 'zzz'],
        'colour short' => ['accent' => '#ABC'],
        'tel' => ['phone' => 'abc'],
        'mobile' => ['mobile' => 'abc'],
        'icon' => ['icon' => 'Bad Name'],
        'icon outside the list' => ['icon2' => 'star'],
        'autocomplete free text' => ['brand' => 'Zeta'],
        // month, year, timezone, rate, slider, time, range, timeRange
        'rate above max' => ['discount_rate' => '101'],
        'rate decimals' => ['discount_rate' => '12.345'],
        'slider off the grid' => ['volume' => 36],
        'slider below min' => ['volume' => -5],
        'slider above max' => ['volume' => 105],
        'slider text' => ['volume' => 'abc'],
        'range order' => ['weight' => ['start' => '5', 'end' => '1']],
        'range bound' => ['weight' => ['start' => '1.5', 'end' => 'abc']],
        'time 24:00' => ['reminder_at' => '24:00'],
        'time 9:5' => ['reminder_at' => '9:5'],
        'time without seconds' => ['alarm_at' => '07:45'],
        'time range bound' => ['business_hours' => ['start' => '25:00', 'end' => '06:00']],
        'time range overnight' => ['business_hours' => ['start' => '22:00', 'end' => '06:00']],
        'month 13' => ['birth_month' => '13'],
        'month padded 07' => ['birth_month' => '07'],
        'year above max' => ['founded_year' => 3000],
        'unknown time zone' => ['timezone' => 'Mars/Base'],
        // keyValue, list, listbox
        'key empty' => ['specs' => [['key' => '', 'value' => 'x']]],
        'key duplicate after trim' => ['specs' => [['key' => '1', 'value' => 'a'], ['key' => '  1  ', 'value' => 'b']]],
        'key value as a string' => ['specs' => 'abc'],
        'key value pairs above max' => ['specs' => array_map(fn (int $i) => ['key' => "k{$i}", 'value' => 'v'], range(1, 21))],
        'list above max' => ['selling_points' => ['a', 'b', 'c', 'd', 'e', 'f', 'g']],
        'list item too long' => ['selling_points' => [str_repeat('a', 41)]],
        'list as an object' => ['selling_points' => ['a' => 'x']],
        'list item not a string' => ['selling_points' => [1]],
        'listbox unknown option' => ['badges' => ['nope']],
        'listbox above max' => ['badges' => ['new', 'hot', 'sale']],
        // when() branches and enableWhen
        'branch field required' => ['shipping_method' => 'home', 'delivery_slot' => null],
        'other branch field required' => ['shipping_method' => 'store', 'store_name' => ''],
        'inactive branch ignored' => ['shipping_method' => 'home', 'delivery_slot' => 'am', 'store_name' => ''],
        'disabled field ignored' => ['has_gift' => false, 'gift_note' => $long],
        'enabled field checked' => ['has_gift' => true, 'gift_note' => $long],
        // upload extra
        'extra not an object' => ['gallery' => $gallery('x')],
        'extra child invalid' => ['gallery' => $gallery((object) ['link' => 'not a url'])],
    ];

    $answers = [];
    foreach ($cases as $label => $overrides) {
        $payload = clone $base;
        foreach ($overrides as $name => $value) {
            $payload->{$name} = $value;
        }
        $response = $this->call('PUT', '/admin/parity-form-fields/1', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['values' => $payload]));
        $answers[] = [
            'label' => $label,
            'payload' => $payload,
            'status' => $response->getStatusCode(),
            'errors' => $response->getStatusCode() === 422 ? json_decode($response->getContent())->errors : null,
        ];
    }
    goParityFieldWrite('validate-fields', $answers);
    expect(array_column($answers, 'status'))->each->toBeIn([200, 422]);
});

// Each case PUTs only the named values to row 1 of parity_chains, in order, and records the
// status, the errors and the row's values afterwards. Cases that pass are written, so later cases
// start from what they stored.
it('writes the Go chained condition answers', function () {
    $this->actingAs(brumeUser(), 'brume');

    $cases = [
        // x false hides c, so its stored "b" decides: note is shown and required.
        'hidden controller keeps its stored value' => ['name' => 'Alpha', 'x' => false, 'customer_id' => '99'],
        'hidden remote select not checked nor written' => ['name' => 'Alpha', 'x' => false, 'note' => 'ok', 'customer_id' => '99'],
        'hidden controller ignores its sent value' => ['name' => 'Alpha', 'x' => false, 'c' => null, 'note' => '', 'customer_id' => '99'],
        // x true shows c; cleared, it hides note and shows customer_id, whose id is checked.
        'shown remote select checked' => ['name' => 'Alpha', 'x' => true, 'c' => null, 'kind' => 'p', 'customer_id' => '99'],
        'shown remote select eligible' => ['name' => 'Alpha', 'x' => true, 'c' => null, 'kind' => 'p', 'customer_id' => '2'],
        // kind is hidden again: not sent, it fails its required rule, so tax fails open.
        'hidden required controller not sent' => ['name' => 'Alpha', 'x' => false, 'tax' => 'toolong'],
        // kind hidden but sent valid: its stored "p" decides, so tax is hidden and not written.
        'hidden controller sent valid' => ['name' => 'Alpha', 'x' => false, 'kind' => 'q', 'tax' => 'toolong'],
    ];

    $answers = [];
    foreach ($cases as $label => $payload) {
        $response = $this->call('PUT', '/admin/parity-chains/1', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['values' => (object) $payload]));
        $answers[] = [
            'label' => $label,
            'payload' => (object) $payload,
            'status' => $response->getStatusCode(),
            'errors' => $response->getStatusCode() === 422 ? json_decode($response->getContent())->errors : null,
            'stored' => DB::table('parity_chains')->where('id', 1)->selectRaw('CAST(x AS INTEGER) AS x, c, note, customer_id, kind, tax')->first(),
        ];
    }
    goParityFieldWrite('validate-conditions', $answers);
    expect(array_column($answers, 'status'))->each->toBeIn([200, 422]);
});
