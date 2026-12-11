<?php

namespace Brume\Settings;

use Brume\Models\Setting;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Key/value settings over `brume_settings`, with the whole map cached under one key and memoized per instance (a singleton,
 * so per request). Reads never throw: a missing table or a failing cache store falls back to the DB, then to the defaults.
 */
class SettingsStore
{
    public const CACHE_KEY = 'brume:settings:v1';

    private const CACHE_TTL = 3600;

    /** @var array<string, mixed>|null */
    private ?array $memo = null;

    /** @return array<string, mixed> Every stored key (flat, dotted) mapped to its value. */
    public function all(): array
    {
        return $this->memo ??= $this->load();
    }

    /** The value, or $default when the key is missing, null or ''. */
    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->all()[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }

    /**
     * Every stored key read from the DB (never the cache) with its rows locked: a save's view of the old values, inside its
     * transaction.
     *
     * @return array<string, mixed>
     */
    public function lockedAll(): array
    {
        return Setting::query()->lockForUpdate()->get()->mapWithKeys(fn (Setting $row) => [$row->key => $row->value])->all();
    }

    /** Upsert the given full keys in one transaction, then forget the cache. Other keys are left alone. */
    public function put(array $values): void
    {
        if ($values === []) {
            return;
        }

        $now = now();
        $rows = [];
        foreach ($values as $key => $value) {
            $rows[] = ['key' => (string) $key, 'value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_at' => $now];
        }

        DB::transaction(fn () => Setting::query()->upsert($rows, ['key'], ['value', 'updated_at']));

        $this->forget();
    }

    /** Drop the cached map and this instance's memo; the next read goes back to the DB. */
    public function forget(): void
    {
        $this->memo = null;

        try {
            $this->cache()->forget(self::CACHE_KEY);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array<string, mixed> */
    private function load(): array
    {
        try {
            $cached = $this->cache()->get(self::CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (Throwable $e) {
            report($e);
        }

        $values = $this->fromDatabase();
        if ($values === null) {
            // Missing table or failed read: defaults for this instance only, never written to the shared cache.
            return [];
        }

        try {
            // A TTL, not forever: a read-then-write race or a failed forget() in put() can leave stale values for at most an hour.
            $this->cache()->put(self::CACHE_KEY, $values, self::CACHE_TTL);
        } catch (Throwable $e) {
            report($e);
        }

        return $values;
    }

    /** @return array<string, mixed>|null null when the table is missing or the read failed. */
    private function fromDatabase(): ?array
    {
        try {
            if (! Schema::hasTable('brume_settings')) {
                return null;
            }

            return Setting::query()->get()->mapWithKeys(fn (Setting $row) => [$row->key => $row->value])->all();
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function cache(): Repository
    {
        return Cache::store(config('brume.settings.cache_store'));
    }
}
