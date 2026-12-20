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
        if (! in_array('id', $names, true)) {
            throw new InvalidArgumentException('The model template expects an id column. Supply --model for custom keys.');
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
