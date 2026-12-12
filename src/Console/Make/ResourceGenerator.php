<?php

namespace Brume\Console\Make;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Builds the PHP source of a Resource from an existing model and its table.
 */
class ResourceGenerator
{
    public const GRID_COLUMNS = 6;

    private const PRIMARY_NAMES = ['name', 'title', 'label', 'subject', 'username', 'email', 'number'];

    private const RELATION_LABELS = ['name', 'title', 'label', 'username', 'email'];

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function generate(string $namespace, string $class, string $modelClass, ?string $title): string
    {
        /** @var Model $model */
        $model = new $modelClass;
        $schema = Schema::connection($model->getConnectionName());
        $table = $model->getTable();
        $columnInfo = $schema->getColumns($table);
        // Attributes left out of toArray() reach the page as null: treat a `$visible` whitelist like `$hidden`.
        $hidden = $model->getHidden();
        if ($model->getVisible() !== []) {
            $hidden = [...$hidden, ...array_diff(array_column($columnInfo, 'name'), $model->getVisible())];
        }
        $guesser = new ColumnGuesser($model->getCasts(), array_values(array_unique($hidden)), $model->getKeyName(), [
            'yes' => __('brume::make.yes'),
            'no' => __('brume::make.no'),
            'json' => __('brume::make.todo_json'),
            'password' => __('brume::make.todo_password'),
        ]);
        $foreignKeys = $this->foreignKeys($schema, $table);

        // The Brume classes and the generated class itself own their short names; models get an alias on a clash.
        $imports = new ImportList($class, ['Brume\\Form\\Form', 'Brume\\Grid\\Grid', 'Brume\\Resource\\Resource', 'Brume\\Options\\OptionSource']);
        $modelAlias = $imports->add($modelClass);

        $columns = [];
        $unused = [];
        foreach ($columnInfo as $column) {
            $relation = $this->relation($schema, $column['name'], $foreignKeys, $modelClass);
            if ($relation !== null) {
                $relation['alias'] = $relation['model'] === $modelClass ? $modelAlias : $imports->add($relation['model']);
            }
            $guess = $guesser->guess($column, $relation);
            // A related model is only imported when its column really became a remote select.
            $unused[$relation['model'] ?? ''] = ($unused[$relation['model'] ?? ''] ?? true) && ! $guess->usesOptionSource;
            $columns[] = $guess;
        }
        $unused = array_keys(array_filter($unused, fn (bool $isUnused, string $class) => $isUnused && $class !== '' && $class !== $modelClass, ARRAY_FILTER_USE_BOTH));

        $title ??= $this->tableComment($schema, $table) ?? Str::headline(class_basename($modelClass));
        $usesOptionSource = collect($columns)->contains(fn (GuessedColumn $column) => $column->usesOptionSource);

        return $this->render($namespace, $class, $modelAlias, $title, $columns, $imports->statements([...$unused, ...($usesOptionSource ? [] : ['Brume\\Options\\OptionSource'])]));
    }

    /**
     * @param  list<GuessedColumn>  $columns
     */
    private function render(string $namespace, string $class, string $model, string $title, array $columns, string $uses): string
    {
        $q = ColumnGuesser::quote(...);
        $grid = $this->gridLines($columns);
        $form = [];
        foreach ($columns as $column) {
            if ($column->form === null) {
                continue;
            }
            if ($column->todo !== null) {
                $form[] = '        // TODO: '.$column->todo;
            }
            $form[] = '        '.($column->commented ? '// ' : '').'$form->'.$column->form.';';
        }

        $gridBody = implode("\n", $grid);
        $formBody = implode("\n", $form);

        return <<<PHP
<?php

namespace {$namespace};

{$uses}

class {$class} extends Resource
{
    protected string \$model = {$model}::class;

    protected string \$name = {$q($title)};

    protected function grid(Grid \$grid): void
    {
{$gridBody}
    }

    protected function form(Form \$form): void
    {
{$formBody}
    }
}

PHP;
    }

    /**
     * @param  list<GuessedColumn>  $columns
     * @return list<string>
     */
    private function gridLines(array $columns): array
    {
        $key = null;
        $trailing = [];
        $shown = [];
        foreach ($columns as $column) {
            if ($column->grid === null) {
                continue;
            }
            if ($column->isKey) {
                $key = $column;
            } elseif ($column->trailing) {
                $trailing[] = $column;
            } elseif (count($shown) < self::GRID_COLUMNS) {
                $shown[] = $column;
            }
        }

        $primary = null;
        foreach (self::PRIMARY_NAMES as $name) {
            foreach ($shown as $column) {
                if ($column->name === $name) {
                    $primary = $column->name;
                    break 2;
                }
            }
        }
        $primary ??= collect($shown)->first(fn (GuessedColumn $column) => $column->isString)?->name;

        $lines = [];
        foreach (array_filter([$key, ...$shown, ...$trailing]) as $column) {
            $calls = $column->grid;
            if ($column->name === $primary) {
                array_unshift($calls, 'primary()');
            }
            $lines[] = '        $grid->column('.ColumnGuesser::quote($column->name).', '.ColumnGuesser::quote($column->label).')'
                .implode('', array_map(fn (string $call) => '->'.$call, $calls)).';';
        }

        return $lines;
    }

    /**
     * @return array<string, string> column => foreign table
     */
    private function foreignKeys($schema, string $table): array
    {
        $keys = [];
        foreach ($schema->getForeignKeys($table) as $foreignKey) {
            if (count($foreignKey['columns']) === 1) {
                $keys[$foreignKey['columns'][0]] = $foreignKey['foreign_table'];
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, string>  $foreignKeys
     * @return array{model: class-string, label: string}|null
     */
    private function relation($schema, string $column, array $foreignKeys, string $modelClass): ?array
    {
        if (! str_ends_with($column, '_id')) {
            return null;
        }
        $namespace = Str::beforeLast($modelClass, '\\');
        $candidates = [];
        if (isset($foreignKeys[$column])) {
            $candidates[] = $namespace.'\\'.Str::studly(Str::singular($foreignKeys[$column]));
        }
        $candidates[] = $namespace.'\\'.Str::studly(Str::beforeLast($column, '_id'));

        foreach (array_unique($candidates) as $candidate) {
            if (! class_exists($candidate) || ! is_subclass_of($candidate, Model::class)) {
                continue;
            }
            /** @var Model $related */
            $related = new $candidate;
            $relatedSchema = Schema::connection($related->getConnectionName());
            if (! $relatedSchema->hasTable($related->getTable())) {
                continue;
            }
            $label = $related->getKeyName();
            foreach (self::RELATION_LABELS as $name) {
                if ($relatedSchema->hasColumn($related->getTable(), $name)) {
                    $label = $name;
                    break;
                }
            }

            return ['model' => $candidate, 'label' => $label];
        }

        return null;
    }

    private function tableComment($schema, string $table): ?string
    {
        foreach ($schema->getTables() as $info) {
            if ($info['name'] === $schema->getConnection()->getTablePrefix().$table) {
                $comment = trim((string) ($info['comment'] ?? ''));

                return $comment !== '' ? $comment : null;
            }
        }

        return null;
    }
}
