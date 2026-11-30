<?php

namespace Brume\Map;

/**
 * Turns an address query into at most five places. The admin geocode route calls the one bound in
 * the container; bind your own to use another service.
 *
 * Implementations throw GeocodeThrottled when they must not make another request yet (the route
 * answers 429) and GeocodeFailed when the service cannot answer (502). Coordinates are plain
 * decimal strings, `lat` within ±90 and `lng` within ±180.
 */
interface Geocoder
{
    /** @return list<array{label: string, lat: string, lng: string}> */
    public function search(string $query, string $locale): array;
}
