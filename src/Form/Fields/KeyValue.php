<?php

namespace Brume\Form\Fields;

use Brume\Form\Structural;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use stdClass;

/**
 * Pairs of strings. The wire value is an ordered `[{key, value}]` list; the stored value is one JSON
 * object `{"key": "value"}` (empty: `{}`), so a numeric-looking key stays a key.
 */
class KeyValue extends Field
{
    public function type(): string
    {
        return 'keyValue';
    }

    /** The schema has no text length for a keyValue. */
    public function minLength(int $length): static
    {
        throw new InvalidArgumentException('A keyValue has no minimum length.');
    }

    public function maxLength(int $length): static
    {
        throw new InvalidArgumentException('A keyValue has no maximum length.');
    }

    public function keyLabel(string $label): static
    {
        $this->schema['keyLabel'] = $label;

        return $this;
    }

    public function valueLabel(string $label): static
    {
        $this->schema['valueLabel'] = $label;

        return $this;
    }

    public function max(int $max): static
    {
        if ($max < 1 || $max > Structural::KEY_VALUE_MAX_PAIRS) {
            throw new InvalidArgumentException('Max pairs must be between 1 and '.Structural::KEY_VALUE_MAX_PAIRS.'.');
        }
        $this->schema['max'] = $max;

        return $this;
    }

    /** Only `required` is a Laravel rule; counts, keys and values are checked by Structural. */
    public function impliedRules(): array
    {
        return [...($this->schema['required'] ?? false) ? ['required'] : [], 'array', 'list'];
    }

    public function normalizeBlank(mixed $input): mixed
    {
        return Structural::normalize('keyValue', $input);
    }

    public function fill(Model $record, mixed $value): void
    {
        if ($this->writer === null && $this->attributeMap === [] && ! str_contains($this->attributeName(), '.')
            && ! $record->hasCast($this->attributeName(), ['array', 'json', 'object', 'collection'])) {
            throw new LogicException('A keyValue attribute requires an array, json, object or collection cast: '.$this->attributeName());
        }
        $pairs = is_array($value) && array_is_list($value) ? Structural::normalizeKeyValue($value) : [];
        if ($this->writer !== null) {
            parent::fill($record, $pairs);

            return;
        }
        // An object, so that `{}` and numeric-looking keys survive JSON encoding.
        $object = new stdClass;
        foreach ($pairs as $pair) {
            $object->{$pair['key']} = $pair['value'];
        }
        $attribute = $this->attributeName();
        $raw = str_contains($attribute, '.') ? null : $record->getRawOriginal($attribute);
        if (is_string($raw) && is_array(json_decode($raw))) {
            // Eloquent compares JSON casts by decoded value, so `{}` over a legacy `[]` (or
            // `{"0":"a"}` over `["a"]`) would count as unchanged and keep the list on disk.
            // Only that shape mismatch is forced; bytes that merely differ are left alone.
            $record->setRawAttributes([...$record->getAttributes(), $attribute => '"stale"'], false);
            $record->syncOriginalAttribute($attribute);
        }
        parent::fill($record, $object);
    }

    /** Wire pairs from an object, a list (keys "0", "1", ...), an empty array or null. */
    protected function normalizeValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $value = json_decode($value);
        }
        if ($value instanceof Collection || $value instanceof \ArrayObject) {
            $value = $value instanceof Collection ? $value->all() : $value->getArrayCopy();
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        $pairs = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $pairs[] = ['key' => (string) $key, 'value' => Structural::text($item)];
        }

        return $pairs;
    }
}
