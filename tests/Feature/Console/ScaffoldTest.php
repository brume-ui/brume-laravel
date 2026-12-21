<?php

use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Tests\Support\JsonSchema;
use Brume\Tests\Support\Make\MakeSupplier;
use Database\Seeders\ScaffoldSupplierSeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $root = $this->scaffoldRoot = sys_get_temp_dir().'/brume-scaffold-'.bin2hex(random_bytes(8));
    mkdir($root.'/app', 0777, true);
    mkdir($root.'/routes');
    file_put_contents($root.'/routes/brume.php', "<?php\n\n// Host routes\n");
    $this->app->useAppPath($root.'/app')->useDatabasePath($root.'/database')->useLangPath($root.'/lang');
    config(['brume.routes.host' => $root.'/routes/brume.php']);
    $this->scaffoldArgs = ['name' => 'Inventory/ScaffoldSupplier', '--table' => 'make_suppliers', '--make-model' => true, '--show' => true, '--action' => true, '--seed' => true, '--lang' => 'zh_TW', '--title' => "Store's suppliers"];
});

afterEach(function () {
    (new Filesystem)->deleteDirectory($this->scaffoldRoot);
});

it('loads the generated model, localized resource, show, action and seeder in an HTTP app', function () {
    $this->artisan('brume:make', $this->scaffoldArgs)->assertSuccessful();
    $root = $this->scaffoldRoot;
    $files = (new Filesystem)->allFiles($root);
    expect($files)->toHaveCount(7);
    foreach ($files as $file) {
        exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file->getPathname()), $output, $code);
        expect($code)->toBe(0, implode("\n", $output));
        if (in_array(explode('/', $file->getRelativePathname())[0], ['app', 'database'], true)) {
            require_once $file->getPathname();
        }
    }
    $strings = require $root.'/lang/zh_TW/brume-scaffold-suppliers.php';
    expect($strings['title'])->toBe("Store's suppliers");
    app()->setLocale('zh_TW');
    Lang::addLines(['brume-scaffold-suppliers.title' => '供應商'], 'zh_TW');
    $this->seed(ScaffoldSupplierSeeder::class);
    $this->seed(ScaffoldSupplierSeeder::class);
    expect(MakeSupplier::query()->sole()->title)->toBe('Sample ScaffoldSupplier');
    $this->actingAs(brumeUser(), 'brume');
    Route::prefix('admin')->middleware([...config('brume.route.middleware'), HandleBrumeRequests::class])->group($root.'/routes/brume.php');
    Route::getRoutes()->refreshNameLookups();
    $url = '/admin/scaffold-suppliers';
    $page = $this->get($url)->assertOk()->viewData('page')['props']['envelope'];
    expect(JsonSchema::errors($page, 'PageEnvelope'))->toBe([])
        ->and(json_encode($page, JSON_UNESCAPED_UNICODE))->toContain('供應商', 'count_selected');
    $this->postJson($url, ['values' => ['title' => 'Tea']])->assertOk();
    $id = MakeSupplier::where('title', 'Tea')->sole()->id;
    $this->putJson("$url/$id", ['values' => ['title' => 'Coffee']])->assertOk();
    $detail = $this->get("$url/$id/show")->assertOk()->viewData('page')['props']['envelope'];
    expect(JsonSchema::errors($detail, 'PageEnvelope'))->toBe([])
        ->and(json_encode($detail))->toContain('Coffee');
    $this->postJson("$url/_brume/actions/count_selected", ['target' => 'batch', 'ids' => [$id]])->assertOk()->assertJsonPath('feedback.toast.message', 'Selected: 1');
});

it('previews changes without creating files and refuses a partial overwrite', function () {
    $root = $this->scaffoldRoot;
    Artisan::call('brume:make', $this->scaffoldArgs + ['--preview' => true]);
    expect(Artisan::output())->toContain('ScaffoldSupplierAction', 'ScaffoldSupplierShow', 'ScaffoldSupplierSeeder', 'Route::brumeResource')
        ->and(is_dir($root.'/app/Models'))->toBeFalse();
    $this->artisan('brume:make', $this->scaffoldArgs)->assertSuccessful();
    $controller = $root.'/app/Http/Controllers/Admin/Inventory/ScaffoldSupplierController.php';
    $action = $root.'/app/Http/Controllers/Admin/Inventory/ScaffoldSupplierAction.php';
    file_put_contents($action, "<?php\n// hand-written\n");
    unlink($controller);
    Artisan::call('brume:make', $this->scaffoldArgs + ['--diff' => true]);
    expect(Artisan::output())->toContain('-// hand-written', '+final class ScaffoldSupplierAction');
    $this->artisan('brume:make', $this->scaffoldArgs + ['--force' => true])->assertFailed();
    expect(is_file($controller))->toBeFalse()->and(file_get_contents($action))->toBe("<?php\n// hand-written\n");
});

it('refuses unsafe names and locales before creating any output', function (string $option, string $input) {
    $this->artisan('brume:make', [$option => $input] + $this->scaffoldArgs)->assertFailed();
    expect((new Filesystem)->allFiles($this->scaffoldRoot))->toHaveCount(1);
})->with([['name', 'Class'], ['name', 'String'], ['name', '/absolute'], ['name', '../Escape'], ['name', 'A\\..\\Escape'], ['--lang', '../../escape'], ['--table', '../orders']]);

it('rejects links in parent directories and configured route destinations before writing', function (string $path) {
    $root = $this->scaffoldRoot;
    $link = $root.'/'.$path;
    $target = $root.'/outside';
    if ($path === 'routes/brume.php') {
        unlink($link);
        file_put_contents($target, "<?php\n");
    } else {
        mkdir($target);
    }
    symlink($target, $link);
    try {
        $this->artisan('brume:make', $this->scaffoldArgs + ['--force' => true])->assertFailed();
        expect(is_link($link))->toBeTrue()->and(is_dir($root.'/app/Models'))->toBeFalse();
        if (is_dir($target)) {
            expect(scandir($target))->toBe(['.', '..']);
        } else {
            expect(file_get_contents($target))->toBe("<?php\n");
        }
    } finally {
        unlink($link);
    }
})->with(['app/Http', 'routes/brume.php', 'lang', 'database']);

it('keeps inferred secrets out of all editable, detail, action and seed templates', function () {
    onScratchConnection(function ($connection, $schema) {
        config(['database.default' => 'scratch']);
        $secrets = ['password', 'api_token', 'salt', 'credential', 'api_key', 'private_key', 'client_secret'];
        $schema->create('private_rows', function ($table) use ($secrets) {
            $table->id();
            $table->string('name');
            foreach ($secrets as $name) {
                $table->string($name)->nullable();
            }
        });
        $this->artisan('brume:make', ['--table' => 'private_rows'] + $this->scaffoldArgs)->assertSuccessful();
        foreach ((new Filesystem)->allFiles($this->scaffoldRoot) as $file) {
            if (str_starts_with($file->getRelativePathname(), 'app/Models/')) {
                expect($file->getContents())->toContain(...$secrets);
            } else {
                expect($file->getContents())->not->toContain(...$secrets);
            }
        }
    });
});

it('refuses custom keys before writing any scaffold files', function (string $kind) {
    onScratchConnection(function ($connection, $schema) use ($kind) {
        config(['database.default' => 'scratch']);
        if ($kind === 'manual') {
            // SQLite INTEGER PRIMARY KEY generates IDs automatically. BIGINT does not.
            $connection->statement('CREATE TABLE '.$connection->getTablePrefix().'custom_keys (id BIGINT PRIMARY KEY, name VARCHAR(40))');
        } else {
            $schema->create('custom_keys', function ($table) use ($kind) {
                $table->string('name');
                if ($kind === 'uuid') {
                    $table->uuid('id')->primary();
                } elseif ($kind === 'composite') {
                    $table->integer('id');
                    $table->primary(['id', 'name']);
                } else {
                    $table->id('other');
                    $table->integer('id');
                }
            });
        }
        $args = ['--table' => 'custom_keys'] + $this->scaffoldArgs;
        $this->artisan('brume:make', $args)->expectsOutputToContain('--model')->assertFailed();
        expect((new Filesystem)->allFiles($this->scaffoldRoot))->toHaveCount(1)
            ->and(file_get_contents($this->scaffoldRoot.'/routes/brume.php'))->toBe("<?php\n\n// Host routes\n");
    });
})->with(['uuid', 'other', 'composite', 'manual']);

it('rejects integer primary keys without SQLite rowid generation', function () {
    onScratchConnection(function ($connection, $schema) {
        config(['database.default' => 'scratch']);
        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement('CREATE TABLE no_rowid (id INTEGER PRIMARY KEY, name TEXT) WITHOUT ROWID');
        } else {
            $schema->create('no_rowid', function ($table) {
                $table->integer('id')->primary();
                $table->string('name');
            });
        }
        $args = ['--table' => 'no_rowid'] + $this->scaffoldArgs;
        $this->artisan('brume:make', $args)->expectsOutputToContain('--model')->assertFailed();
        expect((new Filesystem)->allFiles($this->scaffoldRoot))->toHaveCount(1);
    });
});
