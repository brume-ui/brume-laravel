<?php

namespace Brume\OperationLog;

use Brume\Form\Fields\Field;
use Brume\Form\Form;
use Illuminate\Support\Str;

/**
 * Masks the values of a form's password fields by their type (spec §7), for the operation log of form saves and action
 * input. Values are keyed by top-level path segment, as a form snapshot or an action's input is, while a form's fields are
 * keyed by full path (meta.pin, meta.clients), so a dotted field is found under its first segment.
 */
final class PasswordFields
{
    /**
     * $data with every password field of $fields masked:
     * - a top-level password path: its value becomes the mask (each side of an {"old", "new"} pair);
     * - a dotted password path (inside embeds()): every value under its name within its top-level key;
     * - a repeater or relation row container (rowForm()), top-level or dotted: every value under the name of one of its
     *   row forms' password fields, at any depth of nested rows, within its top-level key.
     * Keys of $data that no field names are left as they are.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, Field>  $fields  keyed by full path
     * @return array<string, mixed>
     */
    public static function mask(array $data, array $fields): array
    {
        foreach ($fields as $path => $field) {
            $path = (string) $path;
            $top = Str::before($path, '.');
            if (! array_key_exists($top, $data)) {
                continue;
            }
            if ($field->type() === 'password') {
                $data[$top] = $top === $path
                    ? (is_array($data[$top]) ? array_map(fn () => Masker::MASK, $data[$top]) : Masker::MASK)
                    : self::maskKeys($data[$top], [Str::afterLast($path, '.')]);
            }
            if (method_exists($field, 'rowForm') && ($names = self::names($field->rowForm())) !== []) {
                $data[$top] = self::maskKeys($data[$top], $names);
            }
        }

        return $data;
    }

    /**
     * The names (last path segment) of a form's password fields, at any depth of nested rows.
     *
     * @return list<string>
     */
    public static function names(Form $form): array
    {
        $names = [];
        foreach ($form->fields() as $path => $field) {
            if ($field->type() === 'password') {
                $names[] = Str::afterLast((string) $path, '.');
            }
            if (method_exists($field, 'rowForm')) {
                $names = [...$names, ...self::names($field->rowForm())];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * $value with every value under a key named in $names replaced by the mask, at any depth.
     *
     * @param  list<string>  $names
     */
    public static function maskKeys(mixed $value, array $names): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = is_string($key) && in_array($key, $names, true) ? Masker::MASK : self::maskKeys($item, $names);
        }

        return $value;
    }
}
