<?php

namespace Brume\Map;

use Brume\Form\Fields\Map;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** `GET _brume/geocode?q=` for the Leaflet map search; the browser never calls the geocoding service itself. */
class GeocodeController
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __invoke(Request $request, Geocoder $geocoder): JsonResponse
    {
        $q = $request->query('q');
        $q = is_string($q) && mb_check_encoding($q, 'UTF-8') ? trim($q) : null;
        $length = $q === null ? 0 : mb_strlen($q);
        if ($length < 2 || $length > 200) {
            $message = __('brume::form.geocode_query');

            return response()->json(['message' => $message, 'errors' => ['q' => [$message]]], 422, self::HEADERS);
        }
        try {
            $results = $geocoder->search($q, app()->getLocale());
        } catch (GeocodeThrottled) {
            return response()->json(['message' => __('brume::form.geocode_throttled')], 429, ['Retry-After' => '1'] + self::HEADERS);
        } catch (Throwable $e) {
            if (! $e instanceof GeocodeFailed) {
                report($e);
            }

            return response()->json(['message' => __('brume::form.geocode_failed')], 502, self::HEADERS);
        }

        return response()->json(['results' => self::places($results)], 200, self::HEADERS);
    }

    /**
     * The usable places of a host geocoder's answer, at most five: a row without a text label or
     * with coordinates that are not numbers within range is skipped, never an error.
     *
     * @return list<array{label: string, lat: string, lng: string}>
     */
    private static function places(mixed $results): array
    {
        $places = [];
        foreach (is_array($results) ? $results : [] as $place) {
            if (! is_array($place) || ! is_string($place['label'] ?? null) || trim($place['label']) === '' || ! mb_check_encoding($place['label'], 'UTF-8')) {
                continue;
            }
            $lat = Map::format($place['lat'] ?? null);
            $lng = Map::format($place['lng'] ?? null);
            if ($lat === null || $lng === null || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
                continue;
            }
            $places[] = ['label' => mb_substr($place['label'], 0, 200), 'lat' => $lat, 'lng' => $lng];
            if (count($places) === NominatimGeocoder::LIMIT) {
                break;
            }
        }

        return $places;
    }
}
