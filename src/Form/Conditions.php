<?php

namespace Brume\Form;

use Brume\Form\Fields\Decimal;
use Brume\Form\Fields\Field;
use InvalidArgumentException;
use JsonSerializable;

final readonly class Conditions implements JsonSerializable
{
    private function __construct(private array $ast) {}

    public static function eq(ConditionPath|array $field, string|int|float|bool|null $value): self
    {
        return self::leaf('eq', $field, ['value' => $value]);
    }

    public static function ne(ConditionPath|array $field, string|int|float|bool|null $value): self
    {
        return self::leaf('ne', $field, ['value' => $value]);
    }

    public static function in(ConditionPath|array $field, array $values): self
    {
        return self::fromArray(['op' => 'in', 'field' => self::path($field)->jsonSerialize(), 'values' => $values]);
    }

    public static function gt(ConditionPath|array $field, int|float $value): self
    {
        return self::leaf('gt', $field, ['value' => $value]);
    }

    public static function gte(ConditionPath|array $field, int|float $value): self
    {
        return self::leaf('gte', $field, ['value' => $value]);
    }

    public static function lt(ConditionPath|array $field, int|float $value): self
    {
        return self::leaf('lt', $field, ['value' => $value]);
    }

    public static function lte(ConditionPath|array $field, int|float $value): self
    {
        return self::leaf('lte', $field, ['value' => $value]);
    }

    public static function contains(ConditionPath|array $field, string $value): self
    {
        return self::leaf('contains', $field, ['value' => $value]);
    }

    public static function empty(ConditionPath|array $field): self
    {
        return self::leaf('empty', $field);
    }

    public static function all(self ...$conditions): self
    {
        return new self(['op' => 'all', 'conditions' => array_map(fn ($c) => $c->ast, $conditions)]);
    }

    public static function any(self ...$conditions): self
    {
        return new self(['op' => 'any', 'conditions' => array_map(fn ($c) => $c->ast, $conditions)]);
    }

    public static function not(self $condition): self
    {
        return new self(['op' => 'not', 'condition' => $condition->ast]);
    }

    private static function leaf(string $op, ConditionPath|array $field, array $rest = []): self
    {
        $field = self::path($field);
        foreach ($rest as $value) {
            if (is_float($value) && ! is_finite($value)) {
                throw new InvalidArgumentException('Condition numbers must be finite.');
            }
        }
        if (str_contains($field->path, '*')) {
            throw new InvalidArgumentException('Conditions require scalar paths.');
        }

        return new self(['op' => $op, 'field' => $field->jsonSerialize()] + $rest);
    }

    public static function fromArray(array $ast): self
    {
        $op = $ast['op'] ?? '';
        $expected = match ($op) {
            'all','any' => ['op', 'conditions'], 'not' => ['op', 'condition'], 'eq','ne','gt','gte','lt','lte','contains' => ['op', 'field', 'value'], 'in' => ['op', 'field', 'values'], 'empty' => ['op', 'field'], default => []
        };
        $keys = array_keys($ast);
        sort($keys);
        sort($expected);
        if ($keys !== $expected || $expected === []) {
            throw new InvalidArgumentException('Invalid condition shape.');
        }
        if (in_array($op, ['all', 'any'], true) && (! is_array($ast['conditions']) || ! array_is_list($ast['conditions']))) {
            throw new InvalidArgumentException('Conditions must be a list.');
        }
        if ($op === 'in' && (! is_array($ast['values']) || ! array_is_list($ast['values']))) {
            throw new InvalidArgumentException('Condition values must be a list.');
        }
        if (isset($ast['field'])) {
            $pathKeys = array_keys($ast['field']);
            sort($pathKeys);
            if ($pathKeys !== ['path', 'scope']) {
                throw new InvalidArgumentException('Invalid condition path shape.');
            }
        }

        if (in_array($op, ['all', 'any'], true)) {
            return self::$op(...array_map(self::fromArray(...), $ast['conditions']));
        }
        if ($op === 'not') {
            return self::not(self::fromArray($ast['condition']));
        }
        if (! in_array($op, ['eq', 'ne', 'in', 'empty', 'contains', 'gt', 'gte', 'lt', 'lte'], true)) {
            throw new InvalidArgumentException('Invalid condition operation.');
        }
        if (($op === 'contains' && ! is_string($ast['value']))
            || (in_array($op, ['gt', 'gte', 'lt', 'lte'], true) && ! is_float($ast['value']) && ! is_int($ast['value']))) {
            throw new InvalidArgumentException('Unexpected comparison operand.');
        }
        $path = new ConditionPath($ast['field']['scope'], $ast['field']['path']);
        foreach ($op === 'in' ? $ast['values'] : ($op === 'empty' ? [] : [$ast['value']]) as $value) {
            if (($value !== null && ! is_scalar($value)) || (is_float($value) && ! is_finite($value))) {
                throw new InvalidArgumentException('Condition operands must be JSON primitives.');
            }
        }

        return self::leaf($op, $path, match ($op) {
            'in' => ['values' => $ast['values']], 'empty' => [], default => ['value' => $ast['value']]
        });
    }

    public function paths(): array
    {
        if (isset($this->ast['conditions'])) {
            return array_merge([], ...array_map(fn ($c) => self::fromArray($c)->paths(), $this->ast['conditions']));
        }
        if ($this->ast['op'] === 'not') {
            return self::fromArray($this->ast['condition'])->paths();
        }

        return [new ConditionPath($this->ast['field']['scope'], $this->ast['field']['path'])];
    }

    /** Every leaf condition with its operator, for declaration checks that depend on the operator. */
    public function leaves(): array
    {
        if (isset($this->ast['conditions'])) {
            return array_merge([], ...array_map(fn ($c) => self::fromArray($c)->leaves(), $this->ast['conditions']));
        }
        if ($this->ast['op'] === 'not') {
            return self::fromArray($this->ast['condition'])->leaves();
        }

        return [[$this->ast['op'], new ConditionPath($this->ast['field']['scope'], $this->ast['field']['path'])]];
    }

    public static function root(string $path): array
    {
        return ConditionPath::root($path)->jsonSerialize();
    }

    public static function row(string $path): array
    {
        return ConditionPath::row($path)->jsonSerialize();
    }

    public static function path(ConditionPath|array $path): ConditionPath
    {
        return $path instanceof ConditionPath ? $path : new ConditionPath($path['scope'], $path['path']);
    }

    public function toArray(): array
    {
        return $this->ast;
    }

    public function jsonSerialize(): array
    {
        return $this->ast;
    }

    public static function canonical(array $def, mixed $value): array
    {
        // keyValue, list and tree: null is a valid empty value; a string, even '', is a wrong shape.
        // A valid value is judged as submitted: blank rows and items are not there.
        if (in_array($def['type'] ?? '', Structural::TYPES, true) && $value !== null) {
            return Structural::hasShape($def['type'], $value) ? [true, Structural::normalize($def['type'], $value, $def)] : [false, $value];
        }
        if ($value === null || $value === '') {
            return [true, $value];
        }
        $type = $def['type'] ?? '';
        if (in_array($type, ['decimal', 'currency', 'rate'], true)) {
            $scale = $def['decimals'];
            $valid = is_string($value) && preg_match('/^[+-]?[0-9]+(?:\.[0-9]{0,'.$scale.'})?$/D', $value);

            return [(bool) $valid, $valid ? (new Decimal('v'))->decimals($scale)->default($value)->valueFor(null) : null];
        }
        if ($type === 'number' || $type === 'slider') {
            return [is_numeric($value) && ! is_bool($value) && is_finite((float) $value), is_numeric($value) ? $value + 0 : $value];
        }
        if (in_array($type, ['range', 'timeRange', 'map'], true)) {
            $bounds = $value instanceof \stdClass ? get_object_vars($value) : $value;
            $valid = is_array($bounds) && ! array_is_list($bounds) && count(array_filter($bounds, fn ($bound) => $bound === null || is_string($bound))) === count($bounds)
                // A point carries only `lat` and `lng`; any other key is a wrong shape.
                && ($type !== 'map' || array_diff(array_keys($bounds), ['lat', 'lng']) === []);

            return [$valid, $value];
        }
        if ($type === 'switch') {
            return [is_bool($value), $value];
        }
        $object = fn ($item) => $item instanceof \stdClass || (is_array($item) && ! array_is_list($item));
        if ($type === 'repeater') {
            return [is_array($value) && array_is_list($value) && count(array_filter($value, $object)) === count($value), $value];
        }
        if ($type === 'relation') {
            $selected = fn ($item) => $object($item) && is_string(data_get($item, 'id')) && data_get($item, 'id') !== '';
            $valid = ($def['multiple'] ?? true)
                ? is_array($value) && array_is_list($value) && count(array_filter($value, $selected)) === count($value)
                : $selected($value);

            return [$valid, $value];
        }
        if (in_array($type, ['multipleSelect', 'checkbox', 'tags'], true)) {
            return [is_array($value) && array_is_list($value) && count(array_filter($value, 'is_string')) === count($value), $value];
        }
        if (in_array($type, ['text', 'textarea', 'markdown', 'richText', 'email', 'url', 'mobile', 'tel', 'color', 'ip', 'icon', 'time', 'captcha', 'password', 'select', 'radio', 'date', 'datetime', 'autocomplete'], true)) {
            return [is_string($value), $value];
        }

        return [true, $value];
    }

    public function evaluate(array $values, ?string $rowPath = null, array $fields = [], array $invalidPaths = []): bool
    {
        $defs = [];
        foreach ($fields as $key => $field) {
            $defs[is_string($key) ? $key : $field['name']] = $field;
        }
        foreach ($this->paths() as $path) {
            $resolved = $path->resolve($rowPath);
            if (in_array($resolved, $invalidPaths, true) || ! self::canonical($defs[$resolved] ?? [], data_get($values, $resolved))[0]) {
                return true;
            }
        }
        $equal = fn ($a, $b) => (is_int($a) || is_float($a)) && (is_int($b) || is_float($b)) ? $a == $b : $a === $b;
        $evaluate = function (array $ast) use (&$evaluate, $values, $rowPath, $defs, $equal): bool {
            $op = $ast['op'];
            if ($op === 'not') {
                return ! $evaluate($ast['condition']);
            }
            if ($op === 'all') {
                foreach ($ast['conditions'] as $c) {
                    if (! $evaluate($c)) {
                        return false;
                    }
                }

                return true;
            }
            if ($op === 'any') {
                foreach ($ast['conditions'] as $c) {
                    if ($evaluate($c)) {
                        return true;
                    }
                }

                return false;
            }
            $path = (new ConditionPath($ast['field']['scope'], $ast['field']['path']))->resolve($rowPath);
            $raw = data_get($values, $path);
            $def = $defs[$path] ?? [];
            if ($op === 'empty') {
                // A map is empty when both coordinates are blank (a wrong shape never gets here).
                if (($def['type'] ?? '') === 'map' && (is_array($raw) || $raw instanceof \stdClass)) {
                    $blank = fn ($bound) => $bound === null || (is_string($bound) && Field::jsTrim($bound) === '');
                    $point = $raw instanceof \stdClass ? get_object_vars($raw) : $raw;

                    return $blank($point['lat'] ?? null) && $blank($point['lng'] ?? null);
                }
                $shown = in_array($def['type'] ?? '', Structural::TYPES, true) && self::canonical($def, $raw)[0] ? self::canonical($def, $raw)[1] : $raw;

                return $shown === null || $shown === '' || $shown === [];
            }
            $value = self::canonical($def, $raw)[1];
            $operand = fn ($v) => in_array($def['type'] ?? '', ['decimal', 'currency', 'rate'], true) && is_string($v) ? (self::canonical($def, $v)[1] ?? $v) : $v;
            if ($op === 'contains') {
                return is_array($value) && in_array($ast['value'], $value, true);
            }
            if (in_array($op, ['gt', 'gte', 'lt', 'lte'], true)) {
                if (! is_numeric($value) || ! is_finite((float) $value)) {
                    return false;
                }
                $n = (float) $value;
                $bound = (float) $ast['value'];

                return match ($op) {
                    'gt' => $n > $bound, 'gte' => $n >= $bound,
                    'lt' => $n < $bound, 'lte' => $n <= $bound,
                };
            }
            if ($op === 'in') {
                foreach ($ast['values'] as $v) {
                    if ($equal($value, $operand($v))) {
                        return true;
                    }
                }

                return false;
            }

            return $op === 'eq' ? $equal($value, $operand($ast['value'])) : ! $equal($value, $operand($ast['value']));
        };

        return $evaluate($this->ast);
    }
}
