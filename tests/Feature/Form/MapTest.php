<?php

use Brume\Form\Conditions;
use Brume\Form\Fields\Map;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Form\FormValidator;
use Brume\Grid\Actions\Action;
use Brume\Grid\Grid;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Models\CellItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MapPlace extends Model
{
    protected $table = 'map_places';

    protected $guarded = [];

    protected $casts = ['blocks' => 'array'];

    public function stops()
    {
        return $this->hasMany(MapStop::class, 'place_id');
    }
}
class MapStop extends Model
{
    protected $table = 'map_stops';

    protected $guarded = [];

    public $timestamps = false;
}

function mapFieldTestForm(?MapPlace $record = null): Form
{
    return Form::make(MapPlace::class)->id('places')->forRecord($record)->submitTo('put', '/places')->urls(fn ($r) => ['edit' => '/places/'.$r->id]);
}

function mapFieldTestErrors(Form $form, array|object|null $values): array
{
    try {
        FormValidator::validate($form, $values);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

function mapFieldTestSave(Form $form, ?Model $record, array $values): array
{
    return (new FormSaver)->save($form, $record, Request::create('/', 'PUT', ['values' => $values]));
}

function mapFieldTestPoint(?Form $form = null, bool $required = false): Form
{
    $form ??= Form::make(MapPlace::class);
    $field = $form->map('spot', 'Spot', 'lat', 'lng');
    $required && $field->required();

    return $form;
}

// Schema

it('serializes the default leaflet map and validates against the vendored schema', function () {
    $form = mapFieldTestForm();
    $form->map('spot', 'Spot', 'lat', 'lng');
    $page = ['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))];
    expect(JsonSchema::errors($page, 'PageEnvelope'))->toBe([]);
    expect(Arr::except($page['page']['form']['nodes'][0]['field'], ['rules']))->toBe([
        'type' => 'map', 'name' => 'spot', 'label' => 'Spot',
        'provider' => 'leaflet', 'center' => ['lat' => 25.0339, 'lng' => 121.5645], 'zoom' => 15,
        'tiles' => ['url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', 'attribution' => '© OpenStreetMap contributors', 'maxZoom' => 19],
        'search' => ['url' => '/admin/_brume/geocode'],
    ]);
});

it('applies the declared options and omits the search without it', function () {
    $form = mapFieldTestForm();
    $form->map('spot', 'Spot', 'lat', 'lng')->height(400)->zoom(12)->center(24.5, 120.25)->withoutSearch();
    $page = ['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))];
    expect(JsonSchema::errors($page, 'PageEnvelope'))->toBe([]);
    $field = $page['page']['form']['nodes'][0]['field'];
    expect($field)->toMatchArray(['height' => 400, 'zoom' => 12, 'center' => ['lat' => 24.5, 'lng' => 120.25]])
        ->and($field)->not->toHaveKey('search');
});

it('emits the google provider with its key and no tiles or search', function () {
    config(['brume.map.google.key' => 'AIza-test', 'brume.map.google.map_id' => 'abc123']);
    $form = mapFieldTestForm();
    $form->map('spot', 'Spot', 'lat', 'lng')->provider('google');
    $page = ['schemaVersion' => '0.4.0', 'page' => $form->toSchema(Request::create('/'))];
    expect(JsonSchema::errors($page, 'PageEnvelope'))->toBe([]);
    $field = $page['page']['form']['nodes'][0]['field'];
    expect($field)->toMatchArray(['provider' => 'google', 'google' => ['key' => 'AIza-test', 'mapId' => 'abc123']])
        ->and($field)->not->toHaveKey('tiles')
        ->and($field['search'])->toEqual((object) []);
    // An empty object on the wire, never a list; the vendored schema accepts it without a url.
    expect(json_encode($page['page']['form']['nodes'][0]['field']['search']))->toBe('{}');
    $quietForm = mapFieldTestForm();
    $quietForm->map('spot', 'Spot', 'lat', 'lng')->provider('google')->withoutSearch();
    $quiet = ['schemaVersion' => '0.4.0', 'page' => $quietForm->toSchema(Request::create('/'))];
    expect($quiet['page']['form']['nodes'][0]['field'])->not->toHaveKey('search')->and(JsonSchema::errors($quiet, 'PageEnvelope'))->toBe([]);
    config(['brume.map.google.map_id' => null]);
    expect(mapFieldTestForm()->map('s', 'S', 'lat', 'lng')->provider('google')->toSchema(null)['google'])->toBe(['key' => 'AIza-test']);
});

it('takes the provider from the config and refuses google without a key when the schema is built', function () {
    config(['brume.map.provider' => 'google', 'brume.map.google.key' => null]);
    $form = mapFieldTestForm();
    $form->map('spot', 'Spot', 'lat', 'lng');
    expect(fn () => $form->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class, 'google');
    config(['brume.map.google.key' => '']);
    expect(fn () => $form->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class);
    config(['brume.map.google.key' => 'k']);
    expect($form->toSchema(Request::create('/'))['form']['nodes'][0]['field']['provider'])->toBe('google');
});

it('checks the declared options', function () {
    $field = new Map('spot', 'Spot', 'lat', 'lng');
    expect(fn () => $field->provider('bing'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->height(159))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->height(801))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->zoom(0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->zoom(21))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->center(90.1, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->center(0, -180.1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $field->attributes(['a' => 'b']))->toThrow(InvalidArgumentException::class)
        ->and($field->height(160)->zoom(20)->center(-90, 180)->settings())->toMatchArray(['height' => 160, 'zoom' => 20]);
});

it('rejects colliding columns, plain contexts and table repeater columns', function () {
    $same = Form::make(MapPlace::class);
    $same->map('a', 'A', 'lat', 'lat');
    expect(fn () => $same->fields())->toThrow(InvalidArgumentException::class);
    $twice = Form::make(MapPlace::class);
    $twice->map('a', 'A', 'lat', 'lng');
    $twice->map('b', 'B', 'lng', 'lat2');
    expect(fn () => $twice->fields())->toThrow(InvalidArgumentException::class);
    $other = Form::make(MapPlace::class);
    $other->text('lat');
    $other->map('a', 'A', 'lat', 'lng');
    expect(fn () => $other->fields())->toThrow(InvalidArgumentException::class);
    expect(fn () => Form::make(MapPlace::class)->map('a.b', 'A', 'lat', 'lng'))->not->toThrow(Exception::class);
    expect(in_array('map', array_map(fn ($f) => $f->type(), Form::make(MapPlace::class)->plainFields()), true))->toBeFalse();
    $table = Form::make(MapPlace::class)->submitTo('post', '/places');
    $repeater = $table->repeater('blocks', 'Blocks', fn (Form $row) => $row->map('spot', 'Spot', 'lat', 'lng'));
    expect(fn () => $repeater->table())->toThrow(InvalidArgumentException::class, 'plain fields');
});

// Validation

it('validates each bound on its own, on the right path', function (mixed $value, array $keys) {
    expect(array_keys(mapFieldTestErrors(mapFieldTestPoint(), ['spot' => $value])))->toBe($keys, json_encode($value));
})->with([
    [null, []], [[], []], [(object) [], []], [['lat' => null, 'lng' => null], []], [['lat' => '', 'lng' => ''], []], [['lat' => ' ', 'lng' => "\u{3000}"], []],
    [['lat' => '25.0339', 'lng' => '121.5645'], []], [['lat' => '+25', 'lng' => '-0'], []], [['lat' => '25.0', 'lng' => '121.1234567'], []],
    [['lat' => '90', 'lng' => '180'], []], [['lat' => '-90', 'lng' => '-180'], []], [['lat' => '90.0000000', 'lng' => '180.0000000'], []],
    [['lat' => '91', 'lng' => '1'], ['spot.lat']], [['lat' => '-90.0000001', 'lng' => '1'], ['spot.lat']], [['lat' => '1', 'lng' => '180.1'], ['spot.lng']],
    [['lat' => '91'], ['spot.lat', 'spot.lng']], [['lat' => '25.03', 'lng' => ''], ['spot.lng']], [['lng' => '1'], ['spot.lat']], [['lat' => null, 'lng' => '1'], ['spot.lat']],
    [['lat' => '91', 'lng' => ''], ['spot.lat', 'spot.lng']], [['lat' => '91', 'lng' => 'abc'], ['spot.lat', 'spot.lng']], [['lat' => '1', 'lng' => 'abc'], ['spot.lng']],
    [['lat' => '1e2', 'lng' => '1'], ['spot.lat']], [['lat' => ' 25', 'lng' => '1'], ['spot.lat']], [['lat' => '25 ', 'lng' => '1'], ['spot.lat']], [['lat' => '25.12345678', 'lng' => '1'], ['spot.lat']],
    [['lat' => '.5', 'lng' => '1'], ['spot.lat']], [['lat' => '25.', 'lng' => '1'], ['spot.lat']], [['lat' => '25,5', 'lng' => '1'], ['spot.lat']], [['lat' => "25\n", 'lng' => '1'], ['spot.lat']],
    [['lat' => '١٢', 'lng' => '1'], ['spot.lat']], [['lat' => '--1', 'lng' => '1'], ['spot.lat']],
    [['lat' => 25, 'lng' => '1'], ['spot.lat']], [['lat' => '1', 'lng' => 1.5], ['spot.lng']], [['lat' => ['1'], 'lng' => '1'], ['spot.lat']], [['lat' => true, 'lng' => '1'], ['spot.lat']],
    ['', ['spot']], ['25,121', ['spot']], [25, ['spot']], [true, ['spot']], [['1', '2'], ['spot']], [['lat' => '1', 'lng' => '1', 'zoom' => '3'], ['spot']], [['x' => '1'], ['spot']],
]);

it('treats a required point with no bound as missing, with one error on the field', function (mixed $value, array $keys) {
    expect(array_keys(mapFieldTestErrors(mapFieldTestPoint(required: true), ['spot' => $value])))->toBe($keys, json_encode($value));
})->with([
    [null, ['spot']], [[], ['spot']], [(object) [], ['spot']], [['lat' => '', 'lng' => ''], ['spot']], [['lat' => null, 'lng' => ' '], ['spot']],
    [['lat' => '1', 'lng' => '2'], []], [['lat' => '1'], ['spot.lng']], [['lat' => '91', 'lng' => ''], ['spot.lat', 'spot.lng']], ['', ['spot']],
]);

it('validates a missing key only when the field is required', function () {
    expect(mapFieldTestErrors(mapFieldTestPoint(), []))->toBe([])->and(array_keys(mapFieldTestErrors(mapFieldTestPoint(required: true), [])))->toBe(['spot']);
});

it('uses the translated messages on the bound', function () {
    $errors = mapFieldTestErrors(mapFieldTestPoint(), ['spot' => ['lat' => '91', 'lng' => '']]);
    expect($errors['spot.lat'])->toBe([__('brume::form.map_lat_range')])->and($errors['spot.lng'])->toBe([__('brume::form.map_lng_required')]);
    expect(mapFieldTestErrors(mapFieldTestPoint(), ['spot' => ['lat' => 'x', 'lng' => '1']])['spot.lat'])->toBe([__('brume::form.map_syntax')])
        ->and(mapFieldTestErrors(mapFieldTestPoint(), ['spot' => 'x'])['spot'])->toBe(['Spot is invalid.']);
});

it('puts a required rule with the client message on the schema', function () {
    $rules = mapFieldTestPoint(required: true)->fields()['spot']->toSchema(null)['rules'];
    expect($rules)->toHaveCount(1)->and($rules[0]['rule'])->toBe('required');
});

// Values and storage

it('stores both bounds as decimals and reads them without trailing zeros', function () {
    $place = MapPlace::create();
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    mapFieldTestSave($form, $place, ['spot' => ['lat' => '+25.0339000', 'lng' => '121.5645']]);
    $fresh = $place->fresh();
    expect((float) $fresh->lat)->toBe(25.0339)->and((float) $fresh->lng)->toBe(121.5645);
    $form = mapFieldTestPoint(mapFieldTestForm($fresh));
    expect($form->toSchema(Request::create('/'))['values']['spot'])->toBe(['lat' => '25.0339', 'lng' => '121.5645']);
    mapFieldTestSave($form, $fresh, ['spot' => ['lat' => '-0', 'lng' => '007.50']]);
    expect($form->toSchema(Request::create('/'))['values']['spot'])->toBe(['lat' => '0', 'lng' => '7.5']);
});

it('clears both columns for an empty point', function (mixed $empty) {
    $place = MapPlace::create(['lat' => '25.0339000', 'lng' => '121.5645000']);
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    mapFieldTestSave($form, $place, ['spot' => $empty]);
    expect($place->fresh()->only(['lat', 'lng']))->toEqual(['lat' => null, 'lng' => null]);
})->with([[null], [[]], [(object) []], [['lat' => ' ', 'lng' => '']]]);

it('writes nothing when validation fails', function (array $value) {
    $place = MapPlace::create(['lat' => '10.0000000', 'lng' => '20.0000000']);
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    expect(fn () => mapFieldTestSave($form, $place, ['spot' => $value]))->toThrow(ValidationException::class);
    expect($place->fresh()->only(['lat', 'lng']))->toEqual(['lat' => '10.0000000', 'lng' => '20.0000000']);
})->with([[['lat' => '91', 'lng' => '1']], [['lat' => '25.03', 'lng' => '']], [['lat' => '1e2', 'lng' => '1']], [['lat' => 5, 'lng' => '1']]]);

it('does not dirty the model when an unchanged point is saved', function (string $stored, array $submitted) {
    $place = MapPlace::create(['lat' => $stored, 'lng' => '121.5645000']);
    $place = $place->fresh();
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    $field = $form->fields()['spot'];
    $field->fill($place, $submitted);
    expect($place->isDirty())->toBeFalse()->and($place->getDirty())->toBe([]);
})->with([
    ['25.0339000', ['lat' => '25.0339', 'lng' => '121.5645']],
    ['25.0339000', ['lat' => '+25.03390', 'lng' => '121.56450']],
    ['25.0339000', ['lat' => '25.0339000', 'lng' => '121.5645000']],
    ['-0.0000000', ['lat' => '0', 'lng' => '121.5645']],
]);

it('leaves updated_at alone for an untouched point and updates it for a change', function () {
    $place = MapPlace::create(['lat' => '25.0339000', 'lng' => '121.5645000']);
    DB::table('map_places')->where('id', $place->id)->update(['updated_at' => '2020-01-01 00:00:00']);
    $place = $place->fresh();
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    mapFieldTestSave($form, $place, ['spot' => ['lat' => '25.0339', 'lng' => '121.5645']]);
    expect(DB::table('map_places')->where('id', $place->id)->value('updated_at'))->toBe('2020-01-01 00:00:00');
    mapFieldTestSave($form, $place->fresh(), ['spot' => ['lat' => '25.0340', 'lng' => '121.5645']]);
    expect(DB::table('map_places')->where('id', $place->id)->value('updated_at'))->not->toBe('2020-01-01 00:00:00');
});

it('formats coordinates from any stored form', function (mixed $input, ?string $expected) {
    expect(Map::format($input))->toBe($expected);
})->with([
    ['25.0339000', '25.0339'], [25.0339, '25.0339'], [25, '25'], [-0.0, '0'], ['-0.00', '0'], ['+5', '5'], ['007', '7'], ['100.0', '100'], ['0.1234567', '0.1234567'],
    [1.0E-7, '0.0000001'], ['1.0E-7', '0.0000001'], [null, null], ['', null], ['abc', null], [[], null], [NAN, null], ['1e999', null], ['-1e999', null], [INF, null], ['25.03390001', '25.0339'], ['25.03390005', '25.0339001'], ['-25.123456789', '-25.1234568'], [25.123456789012, '25.1234568'], ['-0.00000001', '0'], ['180.00000004', '180'],
]);

it('keeps two points of one record apart and reads a model that hides a column as empty', function () {
    $place = MapPlace::create(['lat' => '1.5', 'lng' => '2.5', 'lat2' => '3.5', 'lng2' => '4.5']);
    $form = mapFieldTestForm($place);
    $form->map('a', 'A', 'lat', 'lng');
    $form->map('b', 'B', 'lat2', 'lng2');
    expect($form->toSchema(Request::create('/'))['values'])->toBe(['a' => ['lat' => '1.5', 'lng' => '2.5'], 'b' => ['lat' => '3.5', 'lng' => '4.5']]);
    $place->makeHidden('lat');
    expect($form->toSchema(Request::create('/'))['values']['a'])->toBe(['lat' => null, 'lng' => '2.5']);
});

it('honours custom value and save callbacks', function () {
    $place = MapPlace::create();
    $form = mapFieldTestForm($place);
    $saved = [];
    $form->map('spot', 'Spot', 'lat', 'lng')->value(fn () => ['lat' => '9.50', 'lng' => '8'])->saveUsing(function ($record, $value) use (&$saved) {
        $saved[] = $value;
    });
    expect($form->toSchema(Request::create('/'))['values']['spot'])->toBe(['lat' => '9.5', 'lng' => '8']);
    mapFieldTestSave($form, $place, ['spot' => ['lat' => '1', 'lng' => '2']]);
    expect($saved)->toBe([['lat' => '1', 'lng' => '2']]);
});

it('saves points inside json repeater rows', function () {
    $place = MapPlace::create();
    $declare = fn (Form $form) => $form->repeater('blocks', 'Blocks', fn (Form $row) => $row->map('spot', 'Spot', 'plat', 'plng'));
    $form = mapFieldTestForm($place);
    $declare($form);
    mapFieldTestSave($form, $place, ['blocks' => [['_brume' => ['key' => 'a'], 'spot' => ['lat' => '+25.50', 'lng' => '121']]]]);
    expect($place->fresh()->blocks[0])->toMatchArray(['plat' => '25.5', 'plng' => '121']);
    $form = mapFieldTestForm($place->fresh());
    $declare($form);
    expect($form->toSchema(Request::create('/'))['values']['blocks'][0]['spot'])->toBe(['lat' => '25.5', 'lng' => '121']);
    $schemaRow = $form->toSchema(Request::create('/'))['form']['nodes'][0]['field']['nodes'][0]['field'];
    expect($schemaRow)->not->toHaveKey('defaultValue');
    try {
        mapFieldTestSave($form, $place->fresh(), ['blocks' => [['_brume' => ['key' => 'a'], 'spot' => ['lat' => '91', 'lng' => '']]]]);
        test()->fail('Expected validation failure');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['blocks.0.spot.lat', 'blocks.0.spot.lng']);
    }
    mapFieldTestSave($form, $place->fresh(), ['blocks' => [['_brume' => ['key' => 'a'], 'spot' => null]]]);
    expect($place->fresh()->blocks[0])->toMatchArray(['plat' => null, 'plng' => null]);
});

it('saves points inside relation rows', function () {
    $place = MapPlace::create();
    $stop = $place->stops()->create(['lat' => '1.0000000', 'lng' => '2.0000000']);
    $declare = fn (Form $form) => $form->repeater('stops', 'Stops', fn (Form $row) => $row->map('spot', 'Spot', 'lat', 'lng'))->relation('stops');
    $form = mapFieldTestForm($place);
    $declare($form);
    mapFieldTestSave($form, $place, ['stops' => [
        ['_brume' => ['key' => 'record:'.$stop->id, 'id' => (string) $stop->id], 'spot' => ['lat' => '1', 'lng' => '2']],
        ['_brume' => ['key' => 'new'], 'spot' => ['lat' => '-33.8688', 'lng' => '151.2093']],
    ]]);
    $rows = $place->stops()->orderBy('id')->get();
    expect((float) $rows[1]->lat)->toBe(-33.8688)->and($rows[0]->only(['lat', 'lng']))->toEqual(['lat' => '1.0000000', 'lng' => '2.0000000']);
    try {
        mapFieldTestSave($form, $place->fresh(), ['stops' => [['_brume' => ['key' => 'new'], 'spot' => ['lat' => '95', 'lng' => '1']]]]);
        test()->fail('Expected validation failure');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toBe(['stops.0.spot.lat']);
    }
});

// Conditions

it('lets a condition ask only whether a map is empty', function () {
    $form = Form::make(MapPlace::class)->submitTo('post', '/places');
    $form->map('spot', 'Spot', 'lat', 'lng');
    $form->text('note')->showWhen(Conditions::empty(Conditions::root('spot')));
    expect($form->toSchema(Request::create('/')))->toHaveKey('form');
    $bad = Form::make(MapPlace::class)->submitTo('post', '/places');
    $bad->map('spot', 'Spot', 'lat', 'lng');
    $bad->text('note')->showWhen(Conditions::eq(Conditions::root('spot'), 'x'));
    expect(fn () => $bad->toSchema(Request::create('/')))->toThrow(InvalidArgumentException::class);
});

it('is long and rejected where plain fields are required', function () {
    $fields = fn (Form $form) => $form->map('spot', 'Spot', 'lat', 'lng');
    expect(Form::make(MapPlace::class)->map('spot', 'Spot', 'lat', 'lng')->isLong())->toBeTrue();
    expect(fn () => Grid::make(CellItem::class)->quickCreate($fields)->quickForm())->toThrow(InvalidArgumentException::class)
        ->and(fn () => Action::make('bad', 'Bad')->form($fields))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Form::make(MapPlace::class)->image('cover')->extra($fields))->toThrow(InvalidArgumentException::class);
});

it('rounds a stored value with more than 7 fraction digits, validates it back and keeps the model clean', function () {
    $place = MapPlace::create();
    DB::table('map_places')->where('id', $place->id)->update(['lat' => 25.03390001234, 'lng' => 121.56449999999]);
    $place = $place->fresh();
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    $read = $form->toSchema(Request::create('/'))['values']['spot'];
    expect($read)->toBe(['lat' => '25.0339', 'lng' => '121.5645'])
        ->and(mapFieldTestErrors($form, ['spot' => $read]))->toBe([]);
    $form->fields()['spot']->fill($place, $read);
    expect($place->getDirty())->toBe([]);
    mapFieldTestSave($form, $place, ['spot' => $read]);
    expect($place->fresh()->updated_at)->toEqual($place->updated_at);
});

it('reads an empty point as null, in edit values and JSON rows', function () {
    $place = MapPlace::create();
    $form = mapFieldTestForm($place);
    $form->map('spot', 'Spot', 'lat', 'lng');
    expect($form->toSchema(Request::create('/'))['values']['spot'])->toBeNull();
    $field = Form::make(MapPlace::class)->map('spot', 'Spot', 'lat', 'lng');
    expect($field->valueFromJson(['lat' => null, 'lng' => null]))->toBeNull()
        ->and($field->valueFromJson(['lat' => '1.50', 'lng' => null]))->toBe(['lat' => '1.5', 'lng' => null]);
});

it('reads a stored non-finite number as an empty bound and still refuses it on submit', function () {
    // A decimal column cannot hold such a value (MySQL refuses it), but a text or float column can:
    // set the raw attributes instead of writing them through the database.
    $place = MapPlace::create();
    $place->setRawAttributes(['lat' => '1e999', 'lng' => '2.5'] + $place->getAttributes(), true);
    $form = mapFieldTestPoint(mapFieldTestForm($place));
    expect($form->toSchema(Request::create('/'))['values']['spot'])->toBe(['lat' => null, 'lng' => '2.5']);
    foreach (['1e999', '-1e999', 'INF', 'NAN'] as $bad) {
        expect(array_keys(mapFieldTestErrors($form, ['spot' => ['lat' => $bad, 'lng' => '1']])))->toBe(['spot.lat']);
    }
});
