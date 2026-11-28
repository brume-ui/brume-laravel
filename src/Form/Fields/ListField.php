<?php

namespace Brume\Form\Fields;

use Brume\Form\Structural;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/** An ordered list of free-text strings (duplicates allowed), stored as a JSON list. */
class ListField extends Field
{
    protected array $schema = ['sortable' => true];

    public function type(): string
    {
        return 'list';
    }

    public function min(int $min): static
    {
        if ($min < 0) {
            throw new InvalidArgumentException('Minimum must be nonnegative.');
        }
        $this->schema['min'] = $min;

        return $this;
    }

    public function max(int $max): static
    {
        if ($max < 0 || $max > Structural::LIST_MAX_ITEMS) {
            throw new InvalidArgumentException('Max items must be between 0 and '.Structural::LIST_MAX_ITEMS.'.');
        }
        $this->schema['max'] = $max;

        return $this;
    }

    public function maxLength(int $length): static
    {
        if ($length < 1) {
            throw new InvalidArgumentException('Max length must be positive.');
        }
        $this->schema['maxLength'] = $length;

        return $this;
    }

    public function sortable(bool $on = true): static
    {
        $this->schema['sortable'] = $on;

        return $this;
    }

    public function minLength(int $length): static
    {
        throw new InvalidArgumentException('A list has no minimum item length.');
    }

    /** Only `required` is a Laravel rule; counts and item lengths are checked by Structural. */
    public function impliedRules(): array
    {
        return [...($this->schema['required'] ?? false) ? ['required'] : [], 'array', 'list'];
    }

    public function normalizeBlank(mixed $input): mixed
    {
        return Structural::normalize('list', $input);
    }

    public function fill(Model $record, mixed $value): void
    {
        parent::fill($record, is_array($value) ? Structural::normalizeList(array_values($value)) : []);
    }

    protected function normalizeValue(mixed $value): mixed
    {
        if (is_string($value)) {
            $value = json_decode($value);
        }
        if ($value instanceof Collection) {
            $value = $value->all();
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        return array_map(Structural::text(...), array_values(is_array($value) ? $value : []));
    }
}
