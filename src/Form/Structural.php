<?php

namespace Brume\Form;

use Brume\Form\Fields\Field;
use stdClass;

/**
 * Wire rules of the keyValue, list and tree fields, mirrored from the browser (`structural.ts`).
 * Whitespace is JavaScript's trim() (`Field::jsTrim`); lengths are code points, never bytes.
 */
final class Structural
{
    public const KEY_VALUE_MAX_PAIRS = 200;

    public const KEY_MAX_LENGTH = 255;

    public const VALUE_MAX_LENGTH = 65535;

    public const LIST_MAX_ITEMS = 500;

    public const LIST_ITEM_MAX_LENGTH = 255;

    public const TYPES = ['keyValue', 'list', 'tree'];

    private static function length(string $text): int
    {
        return mb_strlen($text, 'UTF-8');
    }

    /** A string in valid UTF-8, or null (an empty cell); anything else cannot be stored as JSON. */
    private static function text8(mixed $text): bool
    {
        return $text === null || (is_string($text) && mb_check_encoding($text, 'UTF-8'));
    }

    private static function pair(mixed $row): ?array
    {
        if ($row instanceof stdClass) {
            $row = get_object_vars($row);
        }
        // ConvertEmptyStringsToNull turns an empty string into null before Brume sees it, so a
        // null cell is an empty one; anything else that is not a string is a wrong shape.
        if (! is_array($row) || ! array_key_exists('key', $row) || ! array_key_exists('value', $row)) {
            return null;
        }
        [$key, $value] = [$row['key'], $row['value']];
        if (! self::text8($key) || ! self::text8($value)) {
            return null;
        }

        return ['key' => $key ?? '', 'value' => $value ?? ''];
    }

    /** A stored scalar as the text a pair value or list item shows. */
    public static function text(mixed $item): string
    {
        return match (true) {
            is_string($item) => $item,
            $item === null => '',
            is_bool($item) => $item ? 'true' : 'false',
            is_scalar($item) => (string) $item,
            default => json_encode($item) ?: '',
        };
    }

    /** Whether a non-null value has the wire shape of the type; a wrong shape is a plain 422. */
    public static function hasShape(string $type, mixed $value): bool
    {
        if ($value instanceof stdClass || ! is_array($value) || ! array_is_list($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (match ($type) {
                'keyValue' => self::pair($item) === null,
                'tree' => ! is_string($item),
                default => ! self::text8($item),
            }) {
                return false;
            }
        }

        return true;
    }

    /** Trimmed keys, rows with an empty key and an empty value dropped; values are never trimmed. */
    public static function normalizeKeyValue(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $pair = self::pair($row);
            $pair['key'] = Field::jsTrim($pair['key']);
            if ($pair['key'] === '' && $pair['value'] === '') {
                continue;
            }
            $result[] = $pair;
        }

        return $result;
    }

    /** Items stay as typed; whitespace-only items are dropped. */
    public static function normalizeList(array $items): array
    {
        return array_values(array_filter($items, fn ($item) => is_string($item) && Field::jsTrim($item) !== ''));
    }

    /**
     * The value as it is validated and stored; a value of the wrong shape comes back unchanged.
     * A tree needs its declaration (`options`, `mode`) in $settings and drops unknown ids here;
     * the field itself keeps them on a write so that they can be refused.
     */
    public static function normalize(string $type, mixed $value, array $settings = []): mixed
    {
        if ($value === null || ! self::hasShape($type, $value)) {
            return $value;
        }

        return match ($type) {
            'keyValue' => self::normalizeKeyValue($value),
            'tree' => TreeModel::canonical($settings['options'] ?? [], $value, $settings['mode'] ?? 'leaves'),
            default => self::normalizeList($value),
        };
    }

    /**
     * Count and per-row errors of an already normalised value, keyed by the path relative to the
     * field: '' is the field, `2` a list item, `1.key` a keyValue cell. Field errors come first.
     *
     * @return array<string, string>
     */
    public static function errors(string $type, array $settings, array $rows, string $label): array
    {
        $errors = [];
        if ($type === 'tree') {
            return TreeModel::unknown($settings['options'] ?? [], $rows) === [] ? [] : ['' => __('brume::form.tree.unknown', ['attribute' => $label])];
        }
        if ($type === 'list') {
            $max = min($settings['max'] ?? self::LIST_MAX_ITEMS, self::LIST_MAX_ITEMS);
            if (isset($settings['min']) && count($rows) < $settings['min']) {
                $errors[''] = __('brume::form.list.min', ['attribute' => $label, 'min' => $settings['min']]);
            } elseif (count($rows) > $max) {
                $errors[''] = __('brume::form.list.max', ['attribute' => $label, 'max' => $max]);
            }
            $limit = $settings['maxLength'] ?? self::LIST_ITEM_MAX_LENGTH;
            foreach ($rows as $index => $item) {
                if (self::length($item) > $limit) {
                    $errors[(string) $index] = __('brume::form.list.item_length', ['attribute' => $label, 'max' => $limit]);
                }
            }

            return $errors;
        }
        $max = min($settings['max'] ?? self::KEY_VALUE_MAX_PAIRS, self::KEY_VALUE_MAX_PAIRS);
        if (count($rows) > $max) {
            $errors[''] = __('brume::form.key_value.max', ['attribute' => $label, 'max' => $max]);
        }
        $seen = [];
        foreach ($rows as $index => $row) {
            $key = $row['key'];
            if ($key === '') {
                $errors["$index.key"] = __('brume::form.key_value.key_required', ['attribute' => $label]);
            } elseif (self::length($key) > self::KEY_MAX_LENGTH) {
                $errors["$index.key"] = __('brume::form.key_value.key_length', ['attribute' => $label, 'max' => self::KEY_MAX_LENGTH]);
            } elseif (isset($seen['k'.$key])) {
                $errors["$index.key"] = __('brume::form.key_value.key_duplicate', ['attribute' => $label]);
            } elseif ($key[0] === "\0") {
                // PHP cannot hold such a property name in an object; the browser has no such rule.
                $errors["$index.key"] = __('brume::form.key_value.key_invalid', ['attribute' => $label]);
            }
            $seen['k'.$key] = true;
            if (self::length($row['value']) > self::VALUE_MAX_LENGTH) {
                $errors["$index.value"] = __('brume::form.key_value.value_length', ['attribute' => $label, 'max' => self::VALUE_MAX_LENGTH]);
            }
        }

        return $errors;
    }
}
