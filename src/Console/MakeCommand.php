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
        $base = Str::replaceLast('Controller', '', array_pop($segments)) ?: 'Resource';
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
        $source = $generator->generate($namespace, $class, $modelClass, is_string($title) && $title !== '' ? $title : null);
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
        $line = "Route::brumeResource('{$uri}', {$class}::class);";

        if (! $files->exists($routes)) {
            $this->components->warn(__('brume::make.no_routes', ['path' => $routes, 'line' => $line, 'use' => "use {$fqcn};"]));

            return;
        }

        $contents = $files->get($routes);
        if (preg_match('/^\s*use\s+'.preg_quote($fqcn, '/').'\s*;/m', $contents) || str_contains($contents, '\\'.$fqcn.'::class') || str_contains($contents, ' '.$fqcn.'::class')) {
            $this->components->warn(__('brume::make.route_exists', ['class' => $fqcn]));

            return;
        }

        // Another class already imported under the same short name: write the full name instead of a `use`.
        $clash = preg_match('/^\s*use\s+[^;]*(\\\\|\s)'.preg_quote($class, '/').'\s*;/m', $contents) === 1;
        if ($clash) {
            $line = "Route::brumeResource('{$uri}', \\{$fqcn}::class);";
        }

        $append = [];
        foreach (array_filter([$clash ? null : $fqcn, 'Illuminate\\Support\\Facades\\Route']) as $import) {
            if (! preg_match('/^\s*use\s+'.preg_quote($import, '/').'\s*;/m', $contents)) {
                $append[] = "use {$import};";
            }
        }
        $append[] = $line;

        $files->put($routes, rtrim($contents)."\n\n".implode("\n", $append)."\n");
        $this->components->info(__('brume::make.route_added', ['line' => $line]));
    }
}
