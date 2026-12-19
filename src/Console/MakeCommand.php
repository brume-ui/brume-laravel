<?php

namespace Brume\Console;

use Brume\Console\Make\ResourceGenerator;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MakeCommand extends Command
{
    protected $signature = 'brume:make
        {name : The resource, e.g. Order, OrderController or Shop/Order}
        {--model= : The Eloquent model (default App\\Models\\<Name>)}
        {--title= : The page title (default: the table comment or the model name)}
        {--filters : Include search filters for visible scalar columns}
        {--repeater=* : HasMany relation and explicit child columns, e.g. lines:description,amount}
        {--json-field=* : Explicit JSON mapping, e.g. tags:list or attributes:keyValue}
        {--force : Overwrite an existing file}
        {--no-route : Do not add the route to routes/brume.php}';

    protected $description = 'Generate a Brume Resource from an existing model and its table';

    public function handle(ResourceGenerator $generator, Filesystem $files): int
    {
        $name = trim(str_replace('\\', '/', (string) $this->argument('name')), '/');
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
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            $this->components->error(__('brume::make.no_model', ['model' => $modelClass]));

            return self::FAILURE;
        }
        /** @var Model $model */
        $model = new $modelClass;
        if (! Schema::connection($model->getConnectionName())->hasTable($model->getTable())) {
            $this->components->error(__('brume::make.no_table', ['table' => $model->getTable(), 'model' => $modelClass]));

            return self::FAILURE;
        }

        $path = $this->laravel->path(implode('/', ['Http/Controllers/Admin', ...$segments, $class.'.php']));
        $relative = Str::after($path, $this->laravel->basePath().DIRECTORY_SEPARATOR);
        if ($files->exists($path) && ! $this->option('force')) {
            $this->components->error(__('brume::make.exists', ['path' => $relative]));

            return self::FAILURE;
        }

        $title = $this->option('title');
        try {
            $source = $generator->generate($namespace, $class, $modelClass, is_string($title) && $title !== '' ? $title : null,
                (bool) $this->option('filters'), $this->option('repeater'), $this->option('json-field'));
        } catch (\InvalidArgumentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $source);
        $this->components->info(__('brume::make.created', ['path' => $relative]));

        $uri = Str::plural(Str::kebab($base));
        if (! $this->option('no-route')) {
            $this->addRoute($files, $uri, $fqcn, $class);
        }
        $this->components->bulletList([
            __('brume::make.next_menu'),
            __('brume::make.next_review'),
        ]);

        return self::SUCCESS;
    }

    private function addRoute(Filesystem $files, string $uri, string $fqcn, string $class): void
    {
        $routes = (string) config('brume.routes.host', base_path('routes/brume.php'));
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

        $files->put($routes, $updated);
        $this->components->info(__('brume::make.route_added', ['path' => $shown, 'line' => $line]));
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
