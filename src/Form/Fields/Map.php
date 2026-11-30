<?php

namespace Brume\Form\Fields;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use stdClass;

/**
 * A point on a map, edited as two decimal strings (`{ lat, lng }`) and stored in two columns named
 * here only, like `range`. Both blank is "no point" (both columns null); one blank is an error on
 * that bound. Coordinates are stored as decimals and read back without trailing fraction zeros.
 */
class Map extends Field
{
    public const PROVIDERS = ['leaflet', 'google'];

    /** `[+-]digits[.1-7 digits]`: no exponent, no spaces, no `.5`, no `25.`. */
    public const SYNTAX = '/^[+-]?\d+(?:\.\d{1,7})?\z/';

    private ?string $provider = null;

    private bool $search = true;

    public function __construct(string $name, string $label, protected string $latColumn, protected string $lngColumn)
    {
        parent::__construct($name, $label);
        self::assertPath($latColumn);
        self::assertPath($lngColumn);
    }

    public function type(): string
    {
        return 'map';
    }

    public function provider(string $provider): static
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException('Map provider must be leaflet or google.');
        }
        $this->provider = $provider;

        return $this;
    }

    public function height(int $pixels): static
    {
        if ($pixels < 160 || $pixels > 800) {
            throw new InvalidArgumentException('Map height must be between 160 and 800.');
        }
        $this->schema['height'] = $pixels;

        return $this;
    }

    public function zoom(int $zoom): static
    {
        if ($zoom < 1 || $zoom > 20) {
            throw new InvalidArgumentException('Map zoom must be between 1 and 20.');
        }
        $this->schema['zoom'] = $zoom;

        return $this;
    }

    /** Where the map is centred while the field is empty. */
    public function center(float $lat, float $lng): static
    {
        if (! is_finite($lat) || ! is_finite($lng) || abs($lat) > 90 || abs($lng) > 180) {
            throw new InvalidArgumentException('Map center must be within latitude ±90 and longitude ±180.');
        }
        $this->schema['center'] = ['lat' => $lat, 'lng' => $lng];

        return $this;
    }

    /** Hides the address search of a Leaflet map (the coordinate inputs and the map remain). */
    public function withoutSearch(): static
    {
        $this->search = false;

        return $this;
    }

    public function attributes(array $attributes): static
    {
        throw new InvalidArgumentException('Map fields name their two columns in Form::map().');
    }

    public function toSchema(?Model $record = null): array
    {
        $provider = $this->provider ?? (string) config('brume.map.provider', 'leaflet');
        if (! in_array($provider, self::PROVIDERS, true)) {
            throw new InvalidArgumentException('brume.map.provider must be leaflet or google.');
        }
        $options = ['provider' => $provider];
        $center = $this->schema['center'] ?? config('brume.map.center');
        $zoom = $this->schema['zoom'] ?? config('brume.map.zoom');
        if (is_array($center) && isset($center['lat'], $center['lng'])) {
            $options['center'] = ['lat' => $center['lat'] + 0, 'lng' => $center['lng'] + 0];
        }
        if ($zoom !== null) {
            $options['zoom'] = (int) $zoom;
        }
        if ($provider === 'google') {
            $key = config('brume.map.google.key');
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('The google map provider needs brume.map.google.key (BRUME_GOOGLE_MAPS_KEY).');
            }
            $mapId = config('brume.map.google.map_id');
            $options['google'] = ['key' => $key] + (is_string($mapId) && $mapId !== '' ? ['mapId' => $mapId] : []);
        } else {
            $tiles = config('brume.map.tiles');
            if (is_array($tiles) && filled($tiles['url'] ?? null)) {
                $options['tiles'] = ['url' => $tiles['url'], 'attribution' => (string) ($tiles['attribution'] ?? '')]
                    + (isset($tiles['max_zoom']) ? ['maxZoom' => (int) $tiles['max_zoom']] : []);
            }
            if ($this->search) {
                $options['search'] = ['url' => route('brume.geocode', [], false)];
            }
        }
        if ($provider === 'google' && $this->search) {
            // Google's own place search runs in the browser: `search` only has to be present (an object, not a list).
            $options['search'] = (object) [];
        }

        return array_replace(parent::toSchema($record), $options);
    }

    public function impliedRules(): array
    {
        return [...parent::impliedRules(), ...(($this->schema['required'] ?? false) ? [$this->allBlankRule()] : [])];
    }

    /** A required point with both bounds blank counts as missing: one error on the field. */
    private function allBlankRule(): Closure
    {
        return function ($attribute, $value, Closure $fail) {
            $value = $value instanceof stdClass ? get_object_vars($value) : $value;
            if (is_array($value) && $value !== [] && ! array_is_list($value) && self::blank($value['lat'] ?? null) && self::blank($value['lng'] ?? null)) {
                $fail($this->validationMessages['required'] ?? __('validation.required'));
            }
        };
    }

    /** Blank: absent, null, or empty after the browser's trim(). */
    public static function blank(mixed $value): bool
    {
        return $value === null || (is_string($value) && self::jsTrim($value) === '');
    }

    /**
     * Errors of a submitted point, keyed by suffix ('' is the field itself, otherwise `lat` / `lng`).
     * An empty array (JSON `{}` and `[]` look alike once decoded) is an empty point.
     *
     * @return array<string, string>
     */
    public function valueErrors(mixed $value): array
    {
        $value = $value instanceof stdClass ? get_object_vars($value) : $value;
        if ($value === null || $value === []) {
            return [];
        }
        $shape = __('brume::form.map_invalid', ['attribute' => $this->validationLabel()]);
        if (! is_array($value) || array_is_list($value) || array_diff(array_keys($value), ['lat', 'lng']) !== []) {
            return ['' => $shape];
        }
        $errors = [];
        foreach (['lat' => 90, 'lng' => 180] as $bound => $limit) {
            $item = $value[$bound] ?? null;
            if (self::blank($item)) {
                if (! self::blank($value[$bound === 'lat' ? 'lng' : 'lat'] ?? null)) {
                    $errors[$bound] = __('brume::form.map_'.$bound.'_required');
                }
            } elseif (! is_string($item)) {
                $errors[$bound] = $shape;
            } elseif (preg_match(self::SYNTAX, $item) !== 1) {
                $errors[$bound] = __('brume::form.map_syntax');
            } else {
                $number = ltrim($item, '+');
                if (Range::compare($number, (string) $limit) > 0 || Range::compare($number, (string) -$limit) < 0) {
                    $errors[$bound] = __('brume::form.map_'.$bound.'_range');
                }
            }
        }

        return $errors;
    }

    /** Whitespace-only bounds are absent, as in the browser; `{}` decodes to an empty array. */
    public function normalizeBlank(mixed $input): mixed
    {
        $input = $input instanceof stdClass ? get_object_vars($input) : $input;
        if (! is_array($input)) {
            return $input;
        }
        foreach (['lat', 'lng'] as $bound) {
            if (array_key_exists($bound, $input) && is_string($input[$bound]) && self::blank($input[$bound])) {
                $input[$bound] = null;
            }
        }

        return $input;
    }

    public function fill(Model $record, mixed $value): void
    {
        if ($this->writer !== null) {
            parent::fill($record, $value);

            return;
        }
        $value = $value instanceof stdClass ? get_object_vars($value) : $value;
        if ($value !== null && ! is_array($value)) {
            return;
        }
        foreach (['lat' => $this->latColumn, 'lng' => $this->lngColumn] as $bound => $column) {
            $item = $value[$bound] ?? null;
            $stored = is_string($item) && ! self::blank($item) ? self::format($item) : null;
            // An unchanged point is not written: the column may hold `25.0339000` (MySQL decimal)
            // or a float, and neither string-compares equal to the canonical text.
            if (self::format(data_get($record, $column)) === $stored) {
                continue;
            }
            (new Field($column))->fill($record, $stored);
        }
    }

    /** A coordinate as plain decimal text with no `+`, at most 7 fraction digits (rounded) and no trailing fraction zeros; null when it is not a number. */
    public static function format(mixed $value): ?string
    {
        if (is_float($value) || is_int($value)) {
            $value = is_finite((float) $value) ? sprintf('%.7F', $value) : null;
        }
        if (! is_string($value) || ! is_numeric($value)) {
            return null;
        }
        $plain = '/^([+-]?)(\d+)(?:\.(\d*))?$/D';
        if (preg_match($plain, trim($value), $match) !== 1) {
            // An exponent form ("1.0E-7"); 1e999 is numeric text but not a finite number.
            if (! is_finite((float) $value) || preg_match($plain, sprintf('%.7F', (float) $value), $match) !== 1) {
                return null;
            }
        }
        if (strlen($match[3] ?? '') > 7) {
            // More precision than the field accepts (float columns, decimal(x,9)): round half away from zero.
            if (preg_match($plain, number_format((float) $value, 7, '.', ''), $match) !== 1) {
                return null;
            }
        }
        $whole = ltrim($match[2], '0') ?: '0';
        $fraction = rtrim($match[3] ?? '', '0');
        $zero = $whole === '0' && $fraction === '';

        return ($match[1] === '-' && ! $zero ? '-' : '').$whole.($fraction === '' ? '' : '.'.$fraction);
    }

    public function latColumn(): string
    {
        return $this->latColumn;
    }

    public function lngColumn(): string
    {
        return $this->lngColumn;
    }

    public function mappedAttributes(): array
    {
        return ['lat' => $this->latColumn, 'lng' => $this->lngColumn];
    }

    public function valueFromJson(array $stored): mixed
    {
        return self::point(data_get($stored, $this->latColumn), data_get($stored, $this->lngColumn));
    }

    /** The wire value of two stored bounds: `null` when both are empty (what the client's clear button sends). */
    private static function point(mixed $lat, mixed $lng): ?array
    {
        $lat = self::format($lat);
        $lng = self::format($lng);

        return $lat === null && $lng === null ? null : ['lat' => $lat, 'lng' => $lng];
    }

    public function valueFor(?Model $record): mixed
    {
        $value = $record === null ? $this->defaultValue : ($this->reader !== null ? ($this->reader)($record) : ['lat' => $this->readAttribute($record, $this->latColumn), 'lng' => $this->readAttribute($record, $this->lngColumn)]);

        return self::point($value['lat'] ?? null, $value['lng'] ?? null);
    }
}
