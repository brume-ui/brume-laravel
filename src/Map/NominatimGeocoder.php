<?php

namespace Brume\Map;

use Brume\Form\Fields\Map;
use Brume\Form\Fields\Range;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Nominatim (OpenStreetMap) search, configured by `brume.map.geocoder`. Results are cached by the
 * normalised query and the locale, and the whole application makes at most one outbound request
 * per second (a cache lock held for that second), as the usage policy requires. Failures are not cached.
 */
class NominatimGeocoder implements Geocoder
{
    public const LIMIT = 5;

    public function search(string $query, string $locale): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? $query);
        $countries = $this->countryCodes();
        $key = 'brume:geocode:'.hash('sha256', json_encode([mb_strtolower($query), $locale, $countries, $this->config('url')]));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        // Held for its whole ttl on purpose: it is the "one request per second" mark, not a mutex.
        if (! Cache::lock('brume:geocode:throttle', 1)->get()) {
            throw new GeocodeThrottled('Geocoder requests are limited to one per second.');
        }
        $results = $this->request($query, $locale, $countries);
        Cache::put($key, $results, (int) $this->config('cache_ttl'));

        return $results;
    }

    private function request(string $query, string $locale, ?string $countries): array
    {
        try {
            $response = Http::withHeaders(['User-Agent' => (string) $this->config('user_agent')])
                ->acceptJson()
                ->timeout((int) $this->config('timeout'))
                ->get((string) $this->config('url'), array_filter([
                    'q' => $query,
                    'format' => 'jsonv2',
                    'limit' => self::LIMIT,
                    'accept-language' => str_replace('_', '-', $locale),
                    'countrycodes' => $countries,
                ], fn ($value) => $value !== null));
        } catch (ConnectionException $e) {
            throw new GeocodeFailed('The geocoding service could not be reached.', 0, $e);
        }
        $rows = $response->successful() ? $response->json() : null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new GeocodeFailed('The geocoding service answered with status '.$response->status().'.');
        }

        return $this->results($rows);
    }

    /** @return list<array{label: string, lat: string, lng: string}> */
    private function results(array $rows): array
    {
        $results = [];
        foreach ($rows as $row) {
            $label = is_array($row) ? ($row['display_name'] ?? null) : null;
            $lat = is_array($row) ? Map::format($row['lat'] ?? null) : null;
            $lng = is_array($row) ? Map::format($row['lon'] ?? null) : null;
            if (! is_string($label) || $label === '' || $lat === null || $lng === null || ! self::within($lat, 90) || ! self::within($lng, 180)) {
                continue;
            }
            // The same text the coordinate inputs hold: at most 7 fraction digits, no trailing zeros.
            $results[] = ['label' => $label, 'lat' => self::round($lat), 'lng' => self::round($lng)];
            if (count($results) === self::LIMIT) {
                break;
            }
        }

        return $results;
    }

    private static function within(string $value, int $limit): bool
    {
        return Range::compare($value, (string) $limit) <= 0 && Range::compare($value, (string) -$limit) >= 0;
    }

    private static function round(string $value): string
    {
        return Map::format(number_format((float) $value, 7, '.', '')) ?? $value;
    }

    private function countryCodes(): ?string
    {
        $codes = $this->config('country_codes');
        $codes = is_array($codes) ? implode(',', $codes) : $codes;

        return is_string($codes) && trim($codes) !== '' ? strtolower(str_replace(' ', '', $codes)) : null;
    }

    private function config(string $key): mixed
    {
        return config('brume.map.geocoder.'.$key, [
            'url' => 'https://nominatim.openstreetmap.org/search',
            'user_agent' => 'Brume admin panel',
            'country_codes' => null,
            'timeout' => 5,
            'cache_ttl' => 86400,
        ][$key]);
    }
}
