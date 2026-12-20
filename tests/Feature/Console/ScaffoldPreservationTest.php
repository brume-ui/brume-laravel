<?php

use App\Models\AuditProduct;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

it('previews the entire project before protecting hand-written models and linked files', function () {
    Schema::create('audit_products', function (Blueprint $table) {
        $table->id();
        $table->string('title', 90);
        $table->integer('quantity')->nullable();
        $table->string('password')->nullable();
        foreach (['api_token', 'api_key', 'private_key', 'credential', 'salt', 'signingKey', 'access_key'] as $key) {
            $table->string($key)->nullable();
        }
        $table->timestamps();
    });
    $root = sys_get_temp_dir().'/brume-review-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    try {
        foreach (['app', 'routes', 'database', 'lang'] as $dir) {
            $files->ensureDirectoryExists($root.'/'.$dir);
        }
        $this->app->useAppPath($root.'/app')->useDatabasePath($root.'/database')->useLangPath($root.'/lang');
        $routes = $root.'/routes/brume.php';
        config(['brume.routes.host' => $routes]);
        file_put_contents($routes, "<?php\n\n// Host routes\n");
        $snapshot = fn () => collect($files->allFiles($root, true))
            ->mapWithKeys(fn ($file) => [$file->getRelativePathname() => $file->getContents()])->sortKeys()->all();
        $args = ['name' => 'AuditProduct', '--table' => 'audit_products', '--make-model' => true,
            '--show' => true, '--lang' => 'zh_TW', '--seed' => true, '--action' => true];
        $initial = $snapshot();
        foreach (['--preview', '--diff'] as $flag) {
            $this->artisan('brume:make', $args + [$flag => true])->assertSuccessful();
            expect($snapshot())->toBe($initial);
        }
        $this->artisan('brume:make', $args)->assertSuccessful();
        $all = $snapshot();
        expect(count($all))->toBeGreaterThanOrEqual(7);
        $model = $root.'/app/Models/AuditProduct.php';
        require_once $model;
        $instance = new AuditProduct;
        expect($instance->getHidden())->toContain('password', 'api_token', 'api_key', 'private_key', 'credential', 'salt', 'signingKey', 'access_key')
            ->and($instance->isFillable('api_token'))->toBeFalse()
            ->and($instance->isFillable('password'))->toBeFalse();
        expect($all['database/seeders/AuditProductSeeder.php'])->not->toContain('api_token', 'password', 'api_key', 'private_key', 'credential', 'salt', 'signingKey', 'access_key');
        $this->artisan('brume:make', $args)->assertSuccessful();
        expect($snapshot())->toBe($all);
        file_put_contents($model, "\n// KEEP_MANUAL_39\n", FILE_APPEND);
        $edited = $snapshot();
        Artisan::call('brume:make', $args + ['--diff' => true]);
        expect(Artisan::output())->toContain('KEEP_MANUAL_39');
        $this->artisan('brume:make', $args)->assertFailed();
        expect($snapshot())->toBe($edited);
        rename($model, $root.'/manual.php');
        symlink($root.'/manual.php', $model);
        $this->artisan('brume:make', $args)->assertFailed();
        expect(is_link($model))->toBeTrue()
            ->and(file_get_contents($root.'/manual.php'))->toBe($edited['app/Models/AuditProduct.php']);
    } finally {
        $files->deleteDirectory($root);
    }
});
