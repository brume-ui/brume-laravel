<?php

namespace Brume\Console;

use Brume\Console\Make\ColumnGuesser;
use Brume\Console\Make\FilePlan;
use Brume\Console\Make\ResourceGenerator;
use Brume\Console\Make\Scaffold;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\OutputInterface;

class MakeCommand extends Command
{
    protected $signature = 'brume:make
        {name : The resource, e.g. Order, OrderController or Shop/Order}
        {--model= : The Eloquent model (default App\\Models\\<Name>)}
        {--title= : The page title (default: the table comment or the model name)}
        {--filters : Include search filters for visible scalar columns}
        {--repeater=* : HasMany relation and explicit child columns, e.g. lines:description,amount}
        {--json-field=* : Explicit JSON mapping, e.g. tags:list or attributes:keyValue}
        {--make-model : Generate an App model from --table instead of reading an existing model}
        {--table= : Existing database table for --make-model}
        {--show : Include a detail page}
        {--lang= : Locale for the generated page title}
        {--seed : Include a database seeder}
        {--action : Include a count-selected batch action}
        {--preview : Print the planned PHP without writing}
        {--diff : Show the changed lines without writing}
        {--force : Overwrite an existing resource controller}
        {--no-route : Do not add the route to routes/brume.php}';

    protected $description = 'Generate a Brume Resource from an existing model and its table';

    public function handle(ResourceGenerator $generator, Filesystem $files): int
    {
        try {
            return $this->generate($generator, $files);
        } catch (\InvalidArgumentException|\ParseError $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function generate(ResourceGenerator $generator, Filesystem $files): int
    {
        $name = str_replace('\\', '/', (string) $this->argument('name'));
        if (! preg_match('/^[A-Za-z][A-Za-z0-9]*(\/[A-Za-z][A-Za-z0-9]*)*$/D', $name)) {
            $this->components->error(__('brume::make.invalid_name', ['name' => $name]));

            return self::FAILURE;
        }

        $segments = array_map(Str::studly(...), explode('/', $name));
        $base = Str::replaceEnd('Controller', '', array_pop($segments));
        if ($base === '') {
            $this->components->error(__('brume::make.invalid_name', ['name' => $name]));

            return self::FAILURE;
        }
        $class = $base.'Controller';
        $namespace = implode('\\', ['App\\Http\\Controllers\\Admin', ...$segments]);
        $fqcn = $namespace.'\\'.$class;

        $modelClass = ltrim((string) ($this->option('model') ?: 'App\\Models\\'.$base), '\\');
        if (! class_exists($modelClass, false) && ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $modelClass)) {
            throw new \InvalidArgumentException('Expected a model class name.');
        }
        $root = dirname($this->laravel->path());
        $plan = new FilePlan($root, $files);
        $path = $this->laravel->path(implode('/', ['Http/Controllers/Admin', ...$segments, $class.'.php']));
        $uri = Str::plural(Str::kebab($base));
        $locale = $this->option('lang');
        if ($locale !== null && ! preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,34}$/D', $locale)) {
            throw new \InvalidArgumentException('Invalid locale.');
        }
        $prototype = null;
        if ($this->option('make-model')) {
            if ($this->option('model') !== null || $this->option('repeater') !== []) {
                throw new \InvalidArgumentException('--make-model cannot use an existing model or its relationships.');
            }
            $prototype = $model = Scaffold::prototype((string) $this->option('table'));
            $modelSource = Scaffold::model($base, $model);
            if (! $this->parses($modelSource)) {
                throw new \InvalidArgumentException("Invalid PHP model name: {$base}");
            }
            $plan->add($this->laravel->path("Models/{$base}.php"), $modelSource);
        } else {
            if ($this->option('table') !== null) {
                throw new \InvalidArgumentException('--table requires --make-model.');
            }
            if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
                throw new \InvalidArgumentException(__('brume::make.no_model', ['model' => $modelClass]));
            }
            $model = new $modelClass;
            if (! Schema::connection($model->getConnectionName())->hasTable($model->getTable())) {
                throw new \InvalidArgumentException(__('brume::make.no_table', ['table' => $model->getTable(), 'model' => $modelClass]));
            }
        }
        $show = (bool) $this->option('show');
        $action = (bool) $this->option('action');
        $title = $this->option('title');
        $title = is_string($title) && $title !== '' ? $title : null;
        if ($locale !== null) {
            $title ??= Str::headline(class_basename($modelClass));
            $translation = "<?php\n\nreturn ".ColumnGuesser::exportArray(['title' => $title]).";\n";
            $plan->add($this->laravel->langPath("{$locale}/brume-{$uri}.php"), $translation);
        }
        if ($show || $this->option('seed')) {
            $label = Scaffold::label($model);
            if ($show) {
                $plan->add(dirname($path)."/{$base}Show.php", Scaffold::show($namespace, $base, $label));
            }
            if ($this->option('seed')) {
                $plan->add($this->laravel->databasePath("seeders/{$base}Seeder.php"), Scaffold::seed($base, $modelClass, $label));
            }
        }
        if ($action) {
            $plan->add(dirname($path)."/{$base}Action.php", Scaffold::action($namespace, $base));
        }
        $source = $generator->generate($namespace, $class, $modelClass, $title,
            (bool) $this->option('filters'), $this->option('repeater'), $this->option('json-field'),
            $prototype, $show, $action, $locale === null ? null : "brume-{$uri}.title");
        $plan->add($path, $source, (bool) $this->option('force'));
        if (! $this->option('no-route')) {
            $this->addRoute($files, $plan, $uri, $fqcn, $class);
        }
        $plan->apply((bool) $this->option('preview'), (bool) $this->option('diff'), fn ($line) => $this->output->writeln($line, OutputInterface::OUTPUT_RAW));
        if ($this->option('preview') || $this->option('diff')) {
            return self::SUCCESS;
        }
        $this->components->bulletList([
            __('brume::make.next_menu'),
            __('brume::make.next_review'),
        ]);

        return self::SUCCESS;
    }

    private function addRoute(Filesystem $files, FilePlan $plan, string $uri, string $fqcn, string $class): void
    {
        $routes = (string) config('brume.routes.host', base_path('routes/brume.php'));
        $plan->check($routes);
        $shown = Str::after($routes, $this->laravel->basePath().DIRECTORY_SEPARATOR);
        $manual = ["use {$fqcn};", "Route::brumeResource('{$uri}', {$class}::class);"];

        if (! $files->exists($routes)) {
            $this->components->warn(__('brume::make.no_routes', ['path' => $shown, 'lines' => implode(' ', $manual)]));

            return;
        }

        $contents = $files->get($routes);
        $quotedUri = preg_quote($uri, '/');
        $groupImport = '/^\s*use\s+'.preg_quote(Str::beforeLast($fqcn, '\\'), '/').'\\\\\s*\{[^}]*\b'.preg_quote($class, '/').'\b[^}]*\}\s*;/m';
        if (preg_match('/(^|[\s\\\\])'.preg_quote($fqcn, '/').'(\s*;|::class)/m', $contents) || preg_match($groupImport, $contents)
            || preg_match('/brumeResource\(\s*([\'"])'.$quotedUri.'\1/', $contents)) {
            $this->components->warn(__('brume::make.route_exists', ['path' => $shown, 'class' => $fqcn, 'uri' => $uri]));

            return;
        }
        if (str_ends_with(rtrim($contents), '?>')) {
            $this->components->warn(__('brume::make.route_manual', ['path' => $shown, 'lines' => implode(' ', $manual)]));

            return;
        }

        $imports = [];
        preg_match_all('/^\s*use\s+([^;]+);/m', $contents, $matches);
        foreach ($matches[1] as $statement) {
            $imports[] = trim(preg_replace('/\s+/', ' ', $statement));
        }
        $mentions = fn (string $short) => array_values(array_filter($imports, fn (string $import) => preg_match('/(^|[\\\\{,\s])'.$short.'\s*(}|,|$)/', $import) === 1));

        // The facade may already be imported, alone or in a group; another class called Route means the full name.
        $append = [];
        $routeImports = $mentions('Route');
        $facade = 'Route';
        if ($routeImports === []) {
            $append[] = 'use Illuminate\\Support\\Facades\\Route;';
        } elseif (! collect($routeImports)->contains(fn (string $import) => $import === 'Illuminate\\Support\\Facades\\Route'
            || preg_match('/^Illuminate\\\\Support\\\\Facades\\\\\{[^}]*\bRoute\b/', $import) === 1)) {
            $facade = '\\Illuminate\\Support\\Facades\\Route';
        }

        // Another class imported under the controller's short name: write the full name instead of a `use`.
        $target = "{$class}::class";
        if ($mentions($class) === []) {
            array_unshift($append, "use {$fqcn};");
        } else {
            $target = "\\{$fqcn}::class";
        }
        $line = "{$facade}::brumeResource('{$uri}', {$target});";
        $append[] = $line;

        $updated = rtrim($contents)."\n\n".implode("\n", $append)."\n";
        if (! $this->parses($updated)) {
            $this->components->warn(__('brume::make.route_manual', ['path' => $shown, 'lines' => implode(' ', $manual)]));

            return;
        }

        $plan->add($routes, $updated, true);
    }

    private function parses(string $php): bool
    {
        if (! function_exists('exec')) {
            return true;
        }
        $file = tempnam(sys_get_temp_dir(), 'brume-make');
        file_put_contents($file, $php);
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file).' 2>&1', $output, $status);
        @unlink($file);

        return $status === 0;
    }
}
