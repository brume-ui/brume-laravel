<?php

namespace Brume\Map;

use RuntimeException;

/** The geocoder may not make another outbound request yet. */
class GeocodeThrottled extends RuntimeException {}
