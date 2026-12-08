<?php

namespace Brume\OperationLog;

use Brume\BrumeManager;
use Brume\Models\OperationLog;
use Brume\Permissions\Permissions;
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
     * username (string; default user's `username` attribute, else auth identifier), permission, resource,
     * record_key (string|int|list<string|int>|null), changes (array|null; masked here). Never throws.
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

            OperationLog::query()->create([
                'user_id' => $user?->getAuthIdentifier(),
                'username' => mb_substr((string) ($context['username'] ?? $this->username($user)), 0, 191),
                'event' => $event,
                'permission' => $context['permission'] ?? null,
                'resource' => $context['resource'] ?? null,
                'record_key' => is_array($key) ? implode(',', $key) : ($key === null ? null : (string) $key),
                'changes' => is_array($changes) && $changes !== [] ? $this->masker->mask($changes) : null,
                'ip' => request()->ip(),
                'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 512),
            ]);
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
     * {"path": {"old", "new"}} of the top-level paths whose values differ. Values are compared as their json_encode() text, the
     * form they are stored in, so "1" and 1 differ, as do 1 and 1.0. A path missing on one side counts as null. A path in
     * $passwordPaths logs {"old": "***", "new": "***"} when its $submittedPasswords value is non-empty, and nothing otherwise
     * (an empty password field means unchanged).
     *
     * @param  list<string>  $passwordPaths
     * @param  array<string, mixed>  $submittedPasswords
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function diff(array $before, array $after, array $passwordPaths = [], array $submittedPasswords = []): array
    {
        $changes = [];

        foreach (array_keys($after + $before) as $path) {
            if (in_array($path, $passwordPaths, true)) {
                if (filled($submittedPasswords[$path] ?? null)) {
                    $changes[$path] = ['old' => Masker::MASK, 'new' => Masker::MASK];
                }

                continue;
            }

            $old = $before[$path] ?? null;
            $new = $after[$path] ?? null;
            if (json_encode($old) !== json_encode($new)) {
                $changes[$path] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    private function username(?Authenticatable $user): string
    {
        if ($user === null) {
            return '';
        }

        $username = method_exists($user, 'getAttribute') ? $user->getAttribute('username') : null;

        return (string) ($username ?? $user->getAuthIdentifier());
    }
}
