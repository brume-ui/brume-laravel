<?php

namespace Brume\Console\Make;

use BackedEnum;
use Illuminate\Support\Str;

/**
 * Turns one column (as Schema::getColumns() describes it) plus the model's hints into the PHP a
 * generated Resource declares for it. The first matching rule wins; see the phase-5-3 design table.
 */
class ColumnGuesser
{
    private const SKIPPED = ['created_at', 'updated_at', 'deleted_at', 'remember_token'];

    private const TEXT_TYPES = ['text', 'tinytext', 'mediumtext', 'longtext'];

    private const INTEGER_TYPES = ['integer', 'int', 'tinyint', 'smallint', 'mediumint', 'bigint', 'int2', 'int4', 'int8', 'serial', 'bigserial'];

    private const DECIMAL_TYPES = ['decimal', 'numeric', 'money'];

    private const FLOAT_TYPES = ['float', 'double', 'real', 'float4', 'float8', 'double precision'];

    private const JSON_CASTS = ['array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:collection', 'encrypted:object'];

    /**
     * @param  array<string, string>  $casts  the model's getCasts()
     * @param  list<string>  $hidden  the model's getHidden()
     * @param  array{yes: string, no: string, json: string, password: string}  $words  translated text for the generated file
     */
    public function __construct(
        private readonly array $casts,
        private readonly array $hidden,
        private readonly string $keyName,
        private readonly array $words,
        private readonly array $mapping = [],
    ) {}

    /**
     * @param  array{name: string, type_name: string, type: string, nullable: bool, default: mixed, comment: ?string, generation?: mixed, auto_increment?: bool}  $column
     * @param  array{alias: string, label: string}|null  $relation  the related model (by its import alias) for a foreign key
     */
    public function guess(array $column, ?array $relation = null): GuessedColumn
    {
        $name = $column['name'];
        $label = $this->label($column);
        $typeName = strtolower((string) $column['type_name']);
        $type = strtolower((string) $column['type']);
        $rawCast = (string) ($this->casts[$name] ?? '');
        $cast = strtolower($rawCast);
        $hidden = in_array($name, $this->hidden, true);
        $q = self::quote(...);
        $named = "({$q($name)}, {$q($label)})";

        if ($name === $this->keyName) {
            return new GuessedColumn($name, $label, null, ['sortable()'], true, false);
        }
        if ($name === 'password') {
            // Never required, so an edit can leave it empty; a NOT NULL column then needs a value on create.
            $todo = ! $column['nullable'] && $column['default'] === null ? $this->words['password'] : null;

            return new GuessedColumn($name, $label, "password{$named}", null, false, false, todo: $todo);
        }
        // Hidden attributes reach the page as null, so a form field would show them empty and wipe them on save.
        if ($hidden || in_array($name, self::SKIPPED, true) || ! empty($column['generation'])) {
            $listed = $name === 'created_at' && ! $hidden;

            return new GuessedColumn($name, $label, null, $listed ? ['sortable()'] : null, false, false, trailing: $listed);
        }

        $required = ! $column['nullable'] && $column['default'] === null && ! ($column['auto_increment'] ?? false);
        $requiredCall = $required ? ['required()'] : [];
        $min = str_contains($type, 'unsigned') ? ['min(0)'] : [];

        if (in_array($cast, ['boolean', 'bool'], true) || in_array($typeName, ['boolean', 'bool'], true) || str_starts_with($type, 'tinyint(1)')) {
            return $this->column($name, $label, "switch{$named}", [], ["display(fn (\$value) => \$value ? {$q($this->words['yes'])} : {$q($this->words['no'])})"]);
        }

        $enumOptions = $this->enumOptions($rawCast, (string) $column['type']);
        if ($enumOptions !== null) {
            return $this->column($name, $label, "select{$named}->options(".self::exportArray($enumOptions).')', $requiredCall, []);
        }

        if ($relation !== null) {
            if (trim((string) ($column['comment'] ?? '')) === '') {
                $label = Str::headline(Str::replaceEnd('_id', '', $name));
                $named = "({$q($name)}, {$q($label)})";
            }
            $source = "OptionSource::make({$relation['alias']}::class)->label({$q($relation['label'])})";

            return $this->column($name, $label, "select{$named}->remote({$source})", $requiredCall, [], relation: true);
        }

        if (isset($this->mapping[$name])) {
            $shape = $this->mapping[$name];
            if (! in_array($shape, ['list', 'keyValue'], true)
                || ! in_array($cast, ['array', 'json', 'collection', 'object'], true)
                || ($cast === 'object' && $shape === 'list')) {
                throw new \InvalidArgumentException("Incompatible JSON mapping: $name");
            }

            return new GuessedColumn($name, $label, $shape.$named, null, false, false);
        }

        // Infer a flat string collection only from a typed default. Never inspect live records.
        if (in_array($cast, ['array', 'json', 'collection', 'object'], true)) {
            $raw = $column['default'] ?? null;
            if (is_string($raw)) {
                $raw = preg_replace("/^'(.*)'(?:::jsonb?)?$/sD", '$1', trim($raw));
                $value = json_decode($raw);
                if ((is_array($value) || is_object($value)) && count(array_filter((array) $value, 'is_string')) === count((array) $value)) {
                    $type = is_array($value) ? 'list' : 'keyValue';
                    if ($type === 'keyValue' || $cast !== 'object') {
                        return new GuessedColumn($name, $label, $type.$named, null, false, false);
                    }
                }
            }
        }

        // A textarea would send the decoded array back as text and the cast would store a JSON string: leave it to the developer.
        if (in_array($cast, self::JSON_CASTS, true) || in_array($typeName, ['json', 'jsonb'], true)) {
            return new GuessedColumn($name, $label, "textarea{$named}", null, false, false, todo: $this->words['json'], commented: true);
        }

        if (in_array($typeName, self::TEXT_TYPES, true)) {
            return new GuessedColumn($name, $label, "textarea{$named}".($required ? '->required()' : ''), null, false, false);
        }

        if (str_starts_with($cast, 'decimal:') || in_array($typeName, self::DECIMAL_TYPES, true)) {
            $scale = $this->scale($cast, $type);
            $field = "decimal{$named}".($scale !== null ? "->decimals({$scale})" : '');

            return $this->column($name, $label, $field, [...$min, ...$requiredCall], ['numeric()']);
        }

        // Floats have no fixed scale: `decimal` would cap them at 2 places, and a `number` with a whole step takes no decimals.
        if (in_array($cast, ['float', 'double', 'real'], true) || in_array($typeName, self::FLOAT_TYPES, true)) {
            return $this->column($name, $label, "number{$named}->step(0.01)", [...$min, ...$requiredCall], ['numeric()']);
        }

        if (in_array($cast, ['int', 'integer'], true) || in_array($typeName, self::INTEGER_TYPES, true)) {
            return $this->column($name, $label, "number{$named}", [...$min, ...$requiredCall], ['numeric()']);
        }

        if ($typeName === 'year') {
            return $this->column($name, $label, "year{$named}", $requiredCall, []);
        }

        if (in_array($cast, ['date', 'immutable_date'], true) || str_starts_with($cast, 'date:') || $typeName === 'date') {
            return $this->column($name, $label, "date{$named}", $requiredCall, []);
        }

        if (in_array($cast, ['datetime', 'immutable_datetime', 'timestamp'], true) || str_starts_with($cast, 'datetime:') || str_starts_with($cast, 'immutable_datetime:')
            || in_array($typeName, ['datetime', 'datetime2', 'timestamp', 'timestamptz', 'datetimeoffset'], true)) {
            return $this->column($name, $label, "datetime{$named}", $requiredCall, []);
        }

        if (in_array($typeName, ['time', 'timetz'], true)) {
            return $this->column($name, $label, "time{$named}", $requiredCall, []);
        }

        $method = match (true) {
            $name === 'email' || str_ends_with($name, '_email') => 'email',
            in_array($name, ['url', 'link', 'website'], true) || str_ends_with($name, '_url') => 'url',
            default => 'text',
        };
        $length = $this->length($type);

        return $this->column($name, $label, "{$method}{$named}", [...$requiredCall, ...($length !== null ? ["rules('max:{$length}')"] : [])], [], string: true);
    }

    /**
     * @param  list<string>  $formCalls
     * @param  list<string>  $gridCalls
     */
    private function column(string $name, string $label, string $field, array $formCalls, array $gridCalls, bool $string = false, bool $relation = false): GuessedColumn
    {
        $form = $field.implode('', array_map(fn (string $call) => '->'.$call, $formCalls));

        return new GuessedColumn($name, $label, $form, $gridCalls, false, $string, usesOptionSource: $relation);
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
        // Parsed from the type in its original case: the options must match the stored values exactly.
        if (preg_match('/^enum\((.*)\)$/is', $type, $matches)) {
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
