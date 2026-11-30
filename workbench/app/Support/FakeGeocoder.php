<?php

namespace Workbench\App\Support;

use Brume\Map\GeocodeFailed;
use Brume\Map\Geocoder;
use Brume\Map\GeocodeThrottled;

/**
 * Workbench-only geocoder for the e2e suite (bound when BRUME_FAKE_GEOCODER=1): fixed places and
 * the three failure modes, never a request to Nominatim. A query containing 「太頻繁」 is throttled,
 * 「上游故障」 fails upstream and 「查無此地」 finds nothing.
 */
class FakeGeocoder implements Geocoder
{
    public function search(string $query, string $locale): array
    {
        if (str_contains($query, '太頻繁')) {
            throw new GeocodeThrottled;
        }
        if (str_contains($query, '上游故障')) {
            throw new GeocodeFailed;
        }
        if (str_contains($query, '查無此地')) {
            return [];
        }

        return [
            ['label' => '台北車站，台北市中正區', 'lat' => '25.0478', 'lng' => '121.517'],
            ['label' => '西門町，台北市萬華區', 'lat' => '25.0421', 'lng' => '121.5081'],
            ['label' => '松山文創園區，台北市信義區', 'lat' => '25.0439', 'lng' => '121.5606'],
        ];
    }
}
