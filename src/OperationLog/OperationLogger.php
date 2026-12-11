<?php

namespace Brume\OperationLog;

use Brume\BrumeManager;
use Brume\Contracts\BrumeUser;
use Brume\Models\OperationLog;
use Brume\Permissions\Permissions;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Throwable;

/**
 * Writes the operation log (spec §7): one row per event, with the current request's user, IP and user agent. A singleton:
 * Permissions is scoped to the request, so it is resolved on every call rather than kept.
 */
final class OperationLogger
{
    /** Whether this process already reported a failed write (a missing table is reported once, not on every request). */
    private static bool $queryFailureReported = false;

    public function __construct(private BrumeManager $brume, private Masker $masker) {}

    /** Forget process-wide state, e.g. between tests. */
    public static function flushState(): void
    {
        self::$queryFailureReported = false;
    }

    /**
     * Writes one row for the current request. $context keys: user (Authenticatable|null; default Permissions::user()),
     * username (string; default the user's brumeLogin(), else its `username` attribute, else auth identifier), permission, resource,
     * record_key (string|int|list<string|int>|null), changes (array|null; masked here). An event longer than the column's 32
     * characters is cut to 32. Never throws.
     */
    public function record(string $event, array $context = []): void
    {
        if (! config('brume.operation_log.enabled', true)) {
            return;
        }

        try {
            $user = array_key_exists('user', $context) ? $context['user'] : app(Permissions::class)->user();
            $key = $context['record_key'] ?? null;
            $changes = $context['changes'] ?? null;
            $userAgent = request()->userAgent();

            $attributes = [
                'user_id' => $user?->getAuthIdentifier(),
                'username' => mb_substr((string) ($context['username'] ?? $this->username($user)), 0, 191),
                'event' => mb_substr($event, 0, 32),
                'permission' => $context['permission'] ?? null,
                'resource' => $context['resource'] ?? null,
                'record_key' => is_array($key) ? implode(',', $key) : ($key === null ? null : (string) $key),
                'changes' => is_array($changes) && $changes !== [] ? $this->masker->mask($changes) : null,
                'ip' => request()->ip(),
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
            ];

            // Inside a host's open transaction the insert runs under a savepoint: a failed insert then rolls back to it
            // rather than aborting the host's transaction (PostgreSQL refuses every later query of an aborted one).
            $connection = (new OperationLog)->getConnection();
            if ($connection->transactionLevel() > 0) {
                $connection->transaction(fn () => OperationLog::query()->create($attributes));
            } else {
                OperationLog::query()->create($attributes);
            }
        } catch (QueryException $e) {
            if (! self::$queryFailureReported) {
                self::$queryFailureReported = true;
                report($e);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Runs $build, the log-side work around an operation (building a row's context, writing it), and report()s whatever it
     * throws instead of failing the operation, which has already succeeded. Returns $build's result, or null when it threw.
     *
     * @template T
     *
     * @param  Closure(): T  $build
     * @return T|null
     */
    public function guard(Closure $build): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * resource + permission for $route: the catalog key, and the last name requiredFor() lists that is not a view.
     *
     * @return array{resource: ?string, permission: ?string}
     */
    public function routeContext(?Route $route): array
    {
        if ($route === null) {
            return ['resource' => null, 'permission' => null];
        }

        $names = array_filter(
            app(Permissions::class)->requiredFor($route) ?? [],
            fn (string $name) => ! str_ends_with($name, '.view'),
        );

        return [
            'resource' => $this->brume->permissions()->keyForRoute($route),
            'permission' => $names === [] ? null : end($names),
        ];
    }

    /**
     * The permission an action or editable cell was checked against, from Permissions::actionRequirement() or
     * columnRequirement(): the full declared name, else "{resource}.{ability}" (null on a route the catalog does not know).
     *
     * @param  array{0: ?string, 1: ?string}  $requirement  [declared, ability]
     */
    public function requirementPermission(array $requirement, ?Route $route): ?string
    {
        [$declared, $ability] = $requirement;
        if ($declared !== null) {
            return app(Permissions::class)->declaredName($declared, $route);
        }
        $resource = $route !== null ? $this->brume->permissions()->keyForRoute($route) : null;

        return $resource !== null && $ability !== null ? "{$resource}.{$ability}" : null;
    }

    /**
     * {"path": {"old", "new"}} of the top-level paths whose values differ. The keys are the snapshots' top-level segments, so
     * a dotted field (inside embeds()) is not flattened: its change is reported under its first segment, with old and new
     * holding the whole embedded object. Values are compared as their json_encode() text, the
     * form they are stored in, so "1" and 1 differ, as do 1 and 1.0; the key order of an object (an associative array) does not
     * count, the order of a list does. A path missing on one side counts as null. A path in
     * $passwordPaths logs {"old": "***", "new": "***"} when its $submittedPasswords value is non-empty, and nothing otherwise
     * (an empty password field means unchanged), whether or not the snapshots hold the path.
     *
     * @param  list<string>  $passwordPaths
     * @param  array<string, mixed>  $submittedPasswords
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function diff(array $before, array $after, array $passwordPaths = [], array $submittedPasswords = []): array
    {
        $changes = [];

        foreach (array_keys($after + $before + array_flip($passwordPaths)) as $path) {
            if (in_array($path, $passwordPaths, true)) {
                if (filled($submittedPasswords[$path] ?? null)) {
                    $changes[$path] = ['old' => Masker::MASK, 'new' => Masker::MASK];
                }

                continue;
            }

            $old = $before[$path] ?? null;
            $new = $after[$path] ?? null;
            if (json_encode($this->canonical($old)) !== json_encode($this->canonical($new))) {
                $changes[$path] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    /** $value with every associative array (not a list) sorted by key, at any depth. */
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map($this->canonical(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function username(?Authenticatable $user): string
    {
        if ($user === null) {
            return '';
        }

        if ($user instanceof BrumeUser) {
            return $user->brumeLogin();
        }

        $username = method_exists($user, 'getAttribute') ? $user->getAttribute('username') : null;

        return (string) ($username ?? $user->getAuthIdentifier());
    }
}
