<?php

use Brume\Map\GeocodeFailed;
use Brume\Map\Geocoder;
use Brume\Map\NominatimGeocoder;
use Brume\Tests\Support\JsonSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const GEOCODE_TEST_NOMINATIM = 'https://nominatim.openstreetmap.org/search*';

function geocodeTestRows(int $count = 1): array
{
    return array_map(fn (int $i) => ['display_name' => "Place $i, Taipei", 'lat' => '25.0339000', 'lon' => '121.5645000'], range(1, $count));
}

beforeEach(function () {
    Cache::flush();
    Http::preventStrayRequests();
    config(['brume.map.geocoder.user_agent' => 'Brume-Test/1.0 (admin@example.test)']);
});

it('sends an identified, limited search and maps the places the way the field writes them', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response([
        ['display_name' => 'Taipei 101', 'lat' => '25.0339639', 'lon' => '121.5644722'],
        ['display_name' => 'Round', 'lat' => '25.03390001', 'lon' => '+121.5000000'],
        ['display_name' => 'Off the map', 'lat' => '91', 'lon' => '1'],
        ['display_name' => '', 'lat' => '1', 'lon' => '1'],
        ['display_name' => 'No lon', 'lat' => '1'],
        ['display_name' => 'Text', 'lat' => 'abc', 'lon' => '1'],
    ])]);
    $this->actingAs(brumeUser(), 'brume');
    $response = $this->getJson('/admin/_brume/geocode?q='.rawurlencode('  Taipei   101 '));
    $response->assertOk()->assertExactJson(['results' => [
        ['label' => 'Taipei 101', 'lat' => '25.0339639', 'lng' => '121.5644722'],
        ['label' => 'Round', 'lat' => '25.0339', 'lng' => '121.5'],
    ]]);
    expect(JsonSchema::errors($response->json(), 'GeocodeResponse'))->toBe([]);
    Http::assertSentCount(1);
    Http::assertSent(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://nominatim.openstreetmap.org/search?')
            && $request->header('User-Agent') === ['Brume-Test/1.0 (admin@example.test)']
            && $query['q'] === 'Taipei 101' && $query['limit'] === '5' && $query['format'] === 'jsonv2'
            && $query['accept-language'] === 'zh-TW' && ! array_key_exists('countrycodes', $query);
    });
});

it('sends the language of the locale and the optional country codes', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response([])]);
    config(['brume.map.geocoder.country_codes' => ['TW', ' jp']]);
    app()->setLocale('en');
    app(Geocoder::class)->search('Osaka', 'en');
    Http::assertSent(function (Request $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query['accept-language'] === 'en' && $query['countrycodes'] === 'tw,jp';
    });
});

it('returns at most five places and an empty list is a valid answer', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::sequence()->push(geocodeTestRows(8))->push([])]);
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson('/admin/_brume/geocode?q=Cafe')->assertOk()->assertJsonCount(5, 'results');
    $this->travel(2)->seconds();
    $this->getJson('/admin/_brume/geocode?q=Nowhere')->assertOk()->assertExactJson(['results' => []]);
});

it('caches by the normalised query and locale, so a repeat makes no second request', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response(geocodeTestRows())]);
    $geocoder = app(Geocoder::class);
    $first = $geocoder->search('Taipei Main Station', 'zh_TW');
    expect($geocoder->search('  taipei   MAIN station ', 'zh_TW'))->toBe($first);
    Http::assertSentCount(1);
    $this->travel(2)->seconds();
    $geocoder->search('Taipei Main Station', 'en');
    Http::assertSentCount(2);
});

it('does not cache a failure', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::sequence()->push('', 500)->push(geocodeTestRows())]);
    $geocoder = app(Geocoder::class);
    expect(fn () => $geocoder->search('Taipei', 'en'))->toThrow(GeocodeFailed::class);
    $this->travel(2)->seconds();
    expect($geocoder->search('Taipei', 'en'))->toHaveCount(1);
});

it('makes at most one outbound request per second for the whole application and answers 429', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response(geocodeTestRows())]);
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson('/admin/_brume/geocode?q=First')->assertOk();
    $limited = $this->getJson('/admin/_brume/geocode?q=Second');
    $limited->assertStatus(429)->assertHeader('Retry-After', '1')->assertJsonStructure(['message']);
    Http::assertSentCount(1);
    // A cached query is still answered while the limit holds.
    $this->getJson('/admin/_brume/geocode?q=first')->assertOk();
    $this->travel(2)->seconds();
    $this->getJson('/admin/_brume/geocode?q=Second')->assertOk();
    Http::assertSentCount(2);
});

it('answers 502 when the upstream fails, however it fails', function (Closure $fake) {
    Http::fake([GEOCODE_TEST_NOMINATIM => $fake]);
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson('/admin/_brume/geocode?q=Taipei')->assertStatus(502)->assertJsonStructure(['message']);
})->with([
    'server error' => [fn () => Http::response('down', 503)],
    'rate limited upstream' => [fn () => Http::response('slow down', 429)],
    'not json' => [fn () => Http::response('<html>', 200)],
    'an object' => [fn () => Http::response(['error' => 'x'], 200)],
    'timeout' => [function () {
        throw new ConnectionException('cURL error 28: Operation timed out');
    }],
]);

it('answers 422 for a bad query without calling the service', function (string $uri) {
    Http::fake();
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson($uri)->assertStatus(422)->assertJsonValidationErrors(['q']);
    Http::assertNothingSent();
})->with([
    'missing' => ['/admin/_brume/geocode'],
    'empty' => ['/admin/_brume/geocode?q='],
    'blank' => ['/admin/_brume/geocode?q=%20%20%20'],
    'one character' => ['/admin/_brume/geocode?q=a'],
    'too long' => ['/admin/_brume/geocode?q='.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'xxxxxxxxxx'.'x'],
    'an array' => ['/admin/_brume/geocode?q[]=ab'],
    'invalid utf-8' => ['/admin/_brume/geocode?q=%FF%FEab'],
]);

it('accepts the length limits in characters, not bytes', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response([])]);
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson('/admin/_brume/geocode?q='.rawurlencode('台北'))->assertOk();
    $this->travel(2)->seconds();
    $this->getJson('/admin/_brume/geocode?q='.rawurlencode(str_repeat('台', 200)))->assertOk();
    $this->travel(2)->seconds();
    $this->getJson('/admin/_brume/geocode?q='.rawurlencode(str_repeat('台', 201)))->assertStatus(422);
});

it('sits behind the admin login', function () {
    Http::fake();
    $this->get('/admin/_brume/geocode?q=Taipei')->assertRedirect('/admin/login');
    Http::assertNothingSent();
    expect(route('brume.geocode', [], false))->toBe('/admin/_brume/geocode');
});

it('is throttled to 30 requests a minute per client', function () {
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response([])]);
    $this->actingAs(brumeUser(), 'brume');
    foreach (range(1, 30) as $i) {
        $this->getJson('/admin/_brume/geocode?q=a')->assertStatus(422);
    }
    $this->getJson('/admin/_brume/geocode?q=a')->assertStatus(429);
});

it('uses a geocoder bound by the host in place of the default', function () {
    app()->bind(Geocoder::class, fn () => new class implements Geocoder
    {
        public function search(string $query, string $locale): array
        {
            return [['label' => "$query/$locale", 'lat' => '1.5', 'lng' => '2.5']];
        }
    });
    Http::fake();
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson('/admin/_brume/geocode?q=Home')->assertOk()->assertExactJson(['results' => [['label' => 'Home/zh_TW', 'lat' => '1.5', 'lng' => '2.5']]]);
    Http::assertNothingSent();
});

it('answers 502 and reports an unexpected host geocoder error', function () {
    app()->bind(Geocoder::class, fn () => new class implements Geocoder
    {
        public function search(string $query, string $locale): array
        {
            throw new LogicException('boom');
        }
    });
    $this->actingAs(brumeUser(), 'brume');
    $this->withoutExceptionHandling();
    $this->getJson('/admin/_brume/geocode?q=Home')->assertStatus(502);
});

it('binds the Nominatim geocoder by default', function () {
    expect(app(Geocoder::class))->toBeInstanceOf(NominatimGeocoder::class);
});

it('identifies the application in the User-Agent when the host config has no geocoder key', function () {
    config(['brume.map' => ['provider' => 'leaflet'], 'app.url' => 'https://admin.example.test']);
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response([])]);
    app(Geocoder::class)->search('Taipei', 'en');
    Http::assertSent(fn (Request $request) => $request->header('User-Agent') === ['Brume admin panel (https://admin.example.test)']
        && str_starts_with($request->url(), 'https://nominatim.openstreetmap.org/search?'));
});

it('marks every geocode answer as private and not storable', function (string $uri, int $status) {
    Http::fake([GEOCODE_TEST_NOMINATIM => $status === 502 ? Http::response('', 500) : Http::response([])]);
    $this->actingAs(brumeUser(), 'brume');
    if ($status === 429) {
        $this->getJson('/admin/_brume/geocode?q=First')->assertOk();
    }
    $response = $this->getJson($uri)->assertStatus($status);
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
})->with([
    'ok' => ['/admin/_brume/geocode?q=Taipei', 200],
    'bad query' => ['/admin/_brume/geocode?q=a', 422],
    'throttled' => ['/admin/_brume/geocode?q=Second', 429],
    'upstream failure' => ['/admin/_brume/geocode?q=Taipei', 502],
]);

it('skips malformed rows from a host geocoder instead of failing, and caps labels at 200 characters', function () {
    $this->actingAs(brumeUser(), 'brume');
    app()->bind(Geocoder::class, fn () => new class implements Geocoder
    {
        public function search(string $query, string $locale): array
        {
            return [
                ['lat' => '25', 'lng' => '121'],
                ['label' => '', 'lat' => '25', 'lng' => '121'],
                ['label' => ['x'], 'lat' => '25', 'lng' => '121'],
                ['label' => 'no coordinates'],
                ['label' => 'text coordinates', 'lat' => 'north', 'lng' => '121'],
                ['label' => 'out of range', 'lat' => '91', 'lng' => '121'],
                ['label' => 'out of range lng', 'lat' => '25', 'lng' => '-180.5'],
                'not a row',
                ['label' => str_repeat('地', 250), 'lat' => 25.0339, 'lng' => '121.5645000'],
                ['label' => 'good', 'lat' => '+25.5', 'lng' => '121'],
            ];
        }
    });
    $results = $this->getJson('/admin/_brume/geocode?'.http_build_query(['q' => 'ab']))->assertOk()->json('results');
    expect($results)->toHaveCount(2)
        ->and(mb_strlen($results[0]['label']))->toBe(200)
        ->and(array_slice($results[0], 1))->toBe(['lat' => '25.0339', 'lng' => '121.5645'])
        ->and($results[1])->toBe(['label' => 'good', 'lat' => '25.5', 'lng' => '121']);
});

it('answers an empty list when a host geocoder returns something that is not a list of places', function () {
    $this->actingAs(brumeUser(), 'brume');
    app()->bind(Geocoder::class, fn () => new class implements Geocoder
    {
        public function search(string $query, string $locale): array
        {
            return [[], [[]]];
        }
    });
    $this->getJson('/admin/_brume/geocode?'.http_build_query(['q' => 'ab']))->assertOk()->assertJsonPath('results', []);
});

it('skips rows whose coordinates are not finite numbers, from a host geocoder or from Nominatim', function (string $bad) {
    $rows = [['label' => 'Bad', 'lat' => $bad, 'lng' => '1'], ['label' => 'Bad lng', 'lat' => '1', 'lng' => $bad], ['label' => 'Good', 'lat' => '2', 'lng' => '3']];
    app()->bind(Geocoder::class, fn () => new class($rows) implements Geocoder
    {
        public function __construct(private array $rows) {}

        public function search(string $query, string $locale): array
        {
            return $this->rows;
        }
    });
    $this->actingAs(brumeUser(), 'brume');
    $this->getJson('/admin/_brume/geocode?q=Home')->assertOk()->assertExactJson(['results' => [['label' => 'Good', 'lat' => '2', 'lng' => '3']]]);
    app()->forgetInstance(Geocoder::class);
    app()->bind(Geocoder::class, NominatimGeocoder::class);
    Http::fake([GEOCODE_TEST_NOMINATIM => Http::response(array_map(fn ($r) => ['display_name' => $r['label'], 'lat' => $r['lat'], 'lon' => $r['lng']], $rows))]);
    $this->getJson('/admin/_brume/geocode?q=Nominatim')->assertOk()->assertExactJson(['results' => [['label' => 'Good', 'lat' => '2', 'lng' => '3']]]);
})->with(['1e999', '-1e999', 'NAN', 'INF']);
