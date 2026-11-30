<?php

namespace Brume\Map;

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

        return response()->json(['results' => array_map(
            fn (array $place) => ['label' => (string) $place['label'], 'lat' => (string) $place['lat'], 'lng' => (string) $place['lng']],
            array_slice(array_values($results), 0, NominatimGeocoder::LIMIT),
        )], 200, self::HEADERS);
    }
}
