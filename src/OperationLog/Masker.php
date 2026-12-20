<?php

namespace Brume\OperationLog;

/**
 * Replaces sensitive values before an operation log row is written (spec §7): any key, at any depth, whose lower-cased name
 * contains password, token or secret, or that `brume.operation_log.mask` lists by exact name.
 */
final class Masker
{
    public const MASK = '***';

    private const SENSITIVE = ['password', 'token', 'secret'];

    /**
     * Masks keys by name at any depth (password/token/secret substrings, config mask list). Under a sensitive key every value
     * becomes MASK and nested keys are kept, so {"password": {"old": …, "new": …}} logs {"old": "***", "new": "***"}.
     */
    public function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($this->isSensitive((string) $key)) {
                $data[$key] = $this->maskAll($value);
            } elseif (is_array($value)) {
                $data[$key] = $this->mask($value);
            } elseif (is_object($value)) {
                // Custom hooks may supply a DTO or decoded JSON object instead of an array.
                $wire = json_decode(json_encode($value, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
                $data[$key] = is_object($wire) ? (object) $this->mask((array) $wire)
                    : (is_array($wire) ? $this->mask($wire) : $wire);
            }
        }

        return $data;
    }

    public function isSensitive(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE as $word) {
            if (str_contains($lower, $word)) {
                return true;
            }
        }

        return in_array(str_replace(['-', '_'], '', $lower), ['apikey', 'authorization', 'cookie', 'setcookie'], true)
            || in_array($key, (array) config('brume.operation_log.mask', []), true);
    }

    private function maskAll(mixed $value): mixed
    {
        return is_array($value) && $value !== [] ? array_map($this->maskAll(...), $value) : self::MASK;
    }
}
