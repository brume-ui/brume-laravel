<?php

namespace Workbench\App\Support;

/**
 * Whether the workbench runs for the e2e suite: e2e/serve.sh exports BRUME_E2E=1, `composer serve`
 * (a trial with data someone may care about) does not. The demo routes that wipe and reseed data
 * answer 404 without it.
 */
final class E2e
{
    public const FLAG = 'BRUME_E2E';

    public static function enabled(): bool
    {
        return getenv(self::FLAG) === '1';
    }

    /** 404 unless the e2e suite is running. */
    public static function only(): void
    {
        abort_unless(self::enabled(), 404);
    }
}
