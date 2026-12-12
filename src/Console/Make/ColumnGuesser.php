<?php

namespace Brume\Console\Make;

use BackedEnum;
use Illuminate\Support\Str;

/**
 * Turns one column (as Schema::getColumns() describes it) plus the model's hints into the PHP lines a
 * generated Resource declares for it. The first matching rule wins; see the phase-5-3 design table.
 */
class ColumnGuesser
{
    private const SKIPPED = ['created_at', 'updated_at', 'deleted_at', 'remember_token'];

    private const TEXT_TYPES = ['text', 'tinytext', 'mediumtext', 'longtext'];

    private const INTEGER_TYPES = ['integer', 'int', 'tinyint', 'smallint', 'mediumint', 'bigint', 'int2', 'int4', 'int8', 'serial', 'bigserial'];

    private const DECIMAL_TYPES = ['decimal', 'numeric', 'float', 'double', 'real', 'float4', 'float8', 'double precision', 'money'];

    /**
     * @param  array<string, string>  $casts  the model's getCasts()
     * @param  list<string>  $hidden  the model's getHidden()
     */
    public function __construct(
        private readonly array $casts,
        private readonly array $hidden,
        private readonly string $keyName,
        private readonly string $yes,
        private readonly string $no,
        private readonly string $jsonTodo,
    ) {}

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool, default: mixed, comment: ?string, generation?: mixed, auto_increment?: bool}  $column
     * @param  array{model: class-string, label: string}|null  $relation
     */
    public function guess(array $column, ?array $relation = null): GuessedColumn
    {
        $name = $column['name'];
        $label = $this->label($column);
        $typeName = strtolower((string) $column['type_name']);
        $type = strtolower((string) $column['type']);
        $cast = strtolower((string) ($this->casts[$name] ?? ''));
        $rawCast = $this->casts[$name] ?? '';
        $hiddenFromGrid = in_array($name, $this->hidden, true);

        if ($name === $this->keyName) {
            return new GuessedColumn($name, $label, null, ['sortable()'], true, false);
        }
        if (in_array($name, self::SKIPPED, true) || ! empty($column['generation'])) {
            $grid = $name === 'created_at' ? ['sortable()'] : null;

            return new GuessedColumn($name, $label, null, $grid, false, false, trailing: $name === 'created_at');
        }

        $required = ! $column['nullable'] && $column['default'] === null && ! ($column['auto_increment'] ?? false);
        $q = self::quote(...);

        if ($cast === 'boolean' || $cast === 'bool' || $typeName === 'boolean' || $typeName === 'bool' || $type === 'tinyint(1)') {
            return $this->column($name, $label, "switch({$q($name)}, {$q($label)})", [], ["display(fn (\$value) => \$value ? {$q($this->yes)} : {$q($this->no)})"], $hiddenFromGrid);
        }

        $enumOptions = $this->enumOptions($rawCast, $type);
        if ($enumOptions !== null) {
            return $this->column($name, $label, "select({$q($name)}, {$q($label)})->options(".self::exportArray($enumOptions).')', $required ? ['required()'] : [], [], $hiddenFromGrid);
        }

        if ($relation !== null) {
            if (trim((string) ($column['comment'] ?? '')) === '') {
                $label = Str::headline(Str::beforeLast($name, '_id'));
            }
            $short = class_basename($relation['model']);
            $source = "OptionSource::make({$short}::class)->label({$q($relation['label'])})";

            return $this->column($name, $label, "select({$q($name)}, {$q($label)})->remote({$source})", $required ? ['required()'] : [], [], $hiddenFromGrid, imports: [$relation['model'], 'Brume\\Options\\OptionSource']);
        }

        if (in_array($cast, ['array', 'json', 'object', 'collection'], true) || str_starts_with($cast, 'encrypted:array') || in_array($typeName, ['json', 'jsonb'], true)) {
            return new GuessedColumn($name, $label, "textarea({$q($name)}, {$q($label)})", null, false, false, todo: $this->jsonTodo);
        }

        if (in_array($typeName, self::TEXT_TYPES, true)) {
            return new GuessedColumn($name, $label, "textarea({$q($name)}, {$q($label)})".($required ? '->required()' : ''), null, false, false);
        }

        if ($name === 'password') {
            return new GuessedColumn($name, $label, "password({$q($name)}, {$q($label)})", null, false, false);
        }

        if (str_starts_with($cast, 'decimal:') || in_array($cast, ['float', 'double', 'real'], true) || in_array($typeName, self::DECIMAL_TYPES, true)) {
            $scale = $this->scale($cast, $type);
            $field = "decimal({$q($name)}, {$q($label)})".($scale !== null ? "->decimals({$scale})" : '');

            return $this->column($name, $label, $field, $required ? ['required()'] : [], ['numeric()'], $hiddenFromGrid);
        }

        if (in_array($cast, ['int', 'integer'], true) || in_array($typeName, self::INTEGER_TYPES, true)) {
            $calls = str_contains($type, 'unsigned') ? ['min(0)'] : [];

            return $this->column($name, $label, "number({$q($name)}, {$q($label)})", [...$calls, ...($required ? ['required()'] : [])], ['numeric()'], $hiddenFromGrid);
        }

        if (in_array($cast, ['date', 'immutable_date'], true) || str_starts_with($cast, 'date:') || $typeName === 'date') {
            return $this->column($name, $label, "date({$q($name)}, {$q($label)})", $required ? ['required()'] : [], [], $hiddenFromGrid);
        }

        if (in_array($cast, ['datetime', 'immutable_datetime', 'timestamp'], true) || str_starts_with($cast, 'datetime:') || in_array($typeName, ['datetime', 'timestamp', 'timestamptz', 'datetimeoffset'], true)) {
            return $this->column($name, $label, "datetime({$q($name)}, {$q($label)})", $required ? ['required()'] : [], [], $hiddenFromGrid);
        }

        $method = match (true) {
            $name === 'email' || str_ends_with($name, '_email') => 'email',
            in_array($name, ['url', 'link', 'website'], true) || str_ends_with($name, '_url') => 'url',
            default => 'text',
        };
        $calls = $required ? ['required()'] : [];
        $length = $this->length($type);
        if ($length !== null) {
            $calls[] = "rules('max:{$length}')";
        }

        return $this->column($name, $label, "{$method}({$q($name)}, {$q($label)})", $calls, [], $hiddenFromGrid, string: true);
    }

    /**
     * @param  list<string>  $formCalls
     * @param  list<string>  $gridCalls
     * @param  list<string>  $imports
     */
    private function column(string $name, string $label, string $field, array $formCalls, array $gridCalls, bool $hiddenFromGrid, bool $string = false, array $imports = []): GuessedColumn
    {
        $form = $field.implode('', array_map(fn (string $call) => '->'.$call, $formCalls));

        return new GuessedColumn($name, $label, $form, $hiddenFromGrid ? null : $gridCalls, false, $string, imports: $imports);
    }

    private function label(array $column): string
    {
        $comment = trim((string) ($column['comment'] ?? ''));

        return $comment !== '' ? $comment : Str::headline($column['name']);
    }

    /**
     * @return array<string, string>|null
     */
    private function enumOptions(string $cast, string $type): ?array
    {
        if ($cast !== '' && enum_exists($cast) && is_subclass_of($cast, BackedEnum::class)) {
            $options = [];
            foreach ($cast::cases() as $case) {
                $options[(string) $case->value] = Str::headline($case->name);
            }

            return $options;
        }
        if (preg_match('/^enum\((.*)\)$/s', $type, $matches)) {
            preg_match_all("/'((?:[^']|'')*)'/", $matches[1], $values);
            $options = [];
            foreach ($values[1] as $value) {
                $value = str_replace("''", "'", $value);
                $options[$value] = $value;
            }

            return $options;
        }

        return null;
    }

    private function scale(string $cast, string $type): ?int
    {
        if (preg_match('/^decimal:(\d+)$/', $cast, $matches)) {
            return (int) $matches[1];
        }
        if (preg_match('/\(\s*\d+\s*,\s*(\d+)\s*\)/', $type, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private function length(string $type): ?int
    {
        return preg_match('/^(?:var)?char(?:acter varying|acter)?\((\d+)\)/', $type, $matches) ? (int) $matches[1] : null;
    }

    public static function quote(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function exportArray(array $values): string
    {
        $pairs = [];
        foreach ($values as $key => $label) {
            $pairs[] = self::quote((string) $key).' => '.self::quote($label);
        }

        return '['.implode(', ', $pairs).']';
    }
}
