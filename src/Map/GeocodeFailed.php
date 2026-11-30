<?php

namespace Brume\Map;

use RuntimeException;

/** The geocoding service did not answer usefully (network error, timeout, error status, bad body). */
class GeocodeFailed extends RuntimeException {}
