<?php

namespace Brume\Console\Make;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/** Source templates. Inspection uses the table metadata and never loads a generated file. */
final class Scaffold
{
    public static function prototype(string $table): Model
    {
        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table) || ! Schema::hasTable($table)) {
            throw new InvalidArgumentException('Supply an existing table name with --table.');
        }
        $model = (new class extends Model {})->setTable($table);
        $columns = Schema::getColumns($table);
        $names = array_column($columns, 'name');
        $id = array_column($columns, null, 'name')['id'] ?? null;
        $primary = collect(Schema::getIndexes($table))->firstWhere('primary', true);
        // SQLite reports INTEGER PRIMARY KEY even for WITHOUT ROWID tables. Only
        // a rowid alias has no backing primary index (Laravel names it primary).
        $sqlite = $model->getConnection()->getDriverName() === 'sqlite';
        if (($primary['columns'] ?? []) !== ['id']
            || ($sqlite && $primary['name'] !== 'primary')
            || ! ($id['auto_increment'] ?? false)
            || ! in_array(strtolower($id['type_name']), ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'int2', 'int4', 'int8'], true)) {
            throw new InvalidArgumentException('The model template requires a single auto-incrementing integer primary key named id. Supply --model for custom keys.');
        }
        $model->timestamps = in_array('created_at', $names, true) && in_array('updated_at', $names, true);
        $hidden = $casts = [];
        foreach ($columns as $column) {
            $name = $column['name'];
            if (preg_match('/password|passwd|passphrase|secret|token|credential|salt|(api|private|access|auth|signing|encryption)_?key/i', $name)) {
                $hidden[] = $name;
            }
            if ($name === 'password') {
                $casts[$name] = 'hashed';
            } elseif (in_array(strtolower($column['type_name']), ['json', 'jsonb'], true)) {
                $casts[$name] = 'array';
            }
        }

        return $model->setHidden($hidden)->mergeCasts($casts);
    }

    public static function model(string $base, Model $model): string
    {
        $table = ColumnGuesser::quote($model->getTable());
        $timestamps = $model->timestamps ? 'true' : 'false';
        $hidden = '['.implode(', ', array_map(ColumnGuesser::quote(...), $model->getHidden())).']';
        $casts = ColumnGuesser::exportArray(array_diff_key($model->getCasts(), ['id' => true]));

        return <<<PHP
<?php

namespace App\\Models;

class {$base} extends \\Illuminate\\Database\\Eloquent\\Model
{
    protected \$table = {$table};

    public \$timestamps = {$timestamps};

    protected \$hidden = {$hidden};

    protected \$casts = {$casts};
}

PHP;
    }

    public static function show(string $namespace, string $base, ?string $label): string
    {
        $display = $label === null ? '' : ".' · '.(string) \$record->getAttribute(".ColumnGuesser::quote($label).')';

        return <<<PHP
<?php

namespace {$namespace};

use Brume\\Page\\Page;
use Brume\\Widgets\\Text;
use Illuminate\\Database\\Eloquent\\Model;

final class {$base}Show
{
    public static function make(string \$title, Model \$record): Page
    {
        return Page::make(\$title)->body(Text::make('#'.\$record->getKey(){$display}));
    }
}

PHP;
    }

    public static function action(string $namespace, string $base): string
    {
        return <<<PHP
<?php

namespace {$namespace};

use Brume\\Grid\\Actions\\Action;
use Brume\\Grid\\Actions\\Feedback;
use Illuminate\\Support\\Collection;

final class {$base}Action
{
    public static function make(): Action
    {
        return Action::make('count_selected', 'Count selected')
            ->handle(fn (Collection \$rows) => Feedback::toast('success', 'Selected: '.\$rows->count()));
    }
}

PHP;
    }

    public static function seed(string $base, string $model, ?string $label): string
    {
        $example = $label === null ? '[]' : '[['.ColumnGuesser::quote($label)." => 'Sample {$base}']]";

        return <<<PHP
<?php

namespace Database\\Seeders;

final class {$base}Seeder extends \\Illuminate\\Database\\Seeder
{
    /** Supply any additional required attributes for your own table. */
    public function run(array \$rows = {$example}): void
    {
        foreach (\$rows as \$values) {
            \\{$model}::query()->firstOrCreate(\$values);
        }
    }
}

PHP;
    }

    public static function label(Model $model): ?string
    {
        $columns = Schema::connection($model->getConnectionName())->getColumnListing($model->getTable());
        foreach (['name', 'title', 'label', 'subject'] as $key) {
            if (in_array($key, $columns, true) && ! in_array($key, $model->getHidden(), true)
                && ($model->getVisible() === [] || in_array($key, $model->getVisible(), true))) {
                return $key;
            }
        }

        return null;
    }
}
