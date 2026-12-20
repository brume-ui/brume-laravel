<?php

use Brume\BrumeServiceProvider;
use Brume\Form\Drafts;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Models\User;
use Brume\Uploads\TempUpload;
use Brume\Uploads\TempUploads;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// Copied into an isolated application directory for each test.
$app = Application::configure(basePath: __DIR__)
    ->withProviders([BrumeServiceProvider::class])
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(fn (Throwable $error) => response($error->getMessage().' at '.$error->getFile().':'.$error->getLine(), $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500));
    })
    ->withRouting(using: function () {
        // Deliberately test raw session IDs without relying on encrypted cookie name binding.
        Route::middleware(StartSession::class)->match(['GET', 'POST'], config('brume.route.prefix').'/probe', function (Request $request) {
            $profile = config('brume.app');
            $guard = Auth::guard(config('brume.auth.guard'));
            if ($request->isMethod('post')) {
                $migrations = dirname((new ReflectionClass(BrumeServiceProvider::class))->getFileName(), 2).'/database/migrations/';
                (require $migrations.'0001_01_01_000000_create_brume_users_table.php')->up();
                (require $migrations.'2026_12_10_000001_create_brume_form_drafts_table.php')->up();
                (require $migrations.'2026_10_29_000000_create_brume_uploads_table.php')->up();
                (require $migrations.'2026_10_31_000001_add_row_context_to_brume_uploads_table.php')->up();
                DB::table('brume_users')->insert(['id' => 1, 'username' => 'same', 'password' => 'x', 'name' => $request->input('name')]);
                $guard->loginUsingId(1);
                $request->session()->put('private', $profile);
            }
            if (! $guard->check()) {
                return response()->json(['marker' => $request->session()->get('private')], 401);
            }
            $record = $guard->user();
            $form = Form::make(User::class)->id('profile-record')->forRecord($record)->markResourceForm()->steps();
            $form->section('Details', function ($row) {
                $row->text('name');
                $row->file('attachment');
            });
            $disk = Storage::disk(config('brume.uploads.disk'));
            $temp = Storage::disk(config('brume.uploads.temp_disk'));
            if ($request->isMethod('post')) {
                $upload = (new TempUploads)->store($request->file('file'), $form, 'attachment', $form->fields()['attachment']);
                Drafts::save($form, $record, ['name' => $record->name, 'attachment' => ['token' => $upload['token']]], 'section-1');
                if (! Cache::lock('same-lock', 30)->get()) {
                    throw new RuntimeException('Lock namespace leaked.');
                }
                Cache::put('record.1', $record->name, 300);
                $disk->put('same.txt', $request->file('file')->getContent());
                $temp->put('brume-tmp/same.txt', $record->name);
                // Both processes must have written before either one reads back.
                touch(__DIR__.'/'.$profile.'.ready');
                $limit = microtime(true) + 6;
                while (! is_file(__DIR__.'/sales.ready') || ! is_file(__DIR__.'/support.ready')) {
                    if (microtime(true) > $limit) {
                        throw new RuntimeException('Workers failed to overlap.');
                    }
                    usleep(10000);
                }
            }
            $draft = Drafts::find($form, $record);
            $stored = TempUpload::where('token', $draft->values['attachment']['token'])->firstOrFail();
            $grid = Grid::make(User::class)->id('users');
            $grid->column('name');
            $edit = Form::make(User::class)->id('users')->submitTo('put', '/edit');
            $edit->text('name');

            return response()->json([
                'formId' => $edit->toSchema($request)['formId'],
                'gridId' => $grid->toSchema($request)['gridId'],
                'attachment' => $temp->get($stored->path),
                'attachmentGuard' => $stored->guard,
                'profile' => $profile,
                'guard' => config('brume.auth.guard'),
                'identity' => $guard->id(),
                'record' => $record->fresh()->name,
                'draft' => $draft->values['name'],
                'cache' => Cache::get('record.1'),
                'file' => $disk->get('same.txt'),
                'temp' => $temp->get('brume-tmp/same.txt'),
                'marker' => $request->session()->get('private'),
            ]);
        });
    })->create();

$app->afterBootstrapping(LoadConfiguration::class, function ($app) {
    $app['config']->set([
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.env' => 'testing',
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => __DIR__.'/shared-cache', 'lock_path' => __DIR__.'/shared-locks'],
        'session.driver' => 'file',
        'session.files' => __DIR__.'/shared-sessions',
        'session.path' => '/',
    ]);
    foreach (['sales', 'support'] as $name) {
        $app['config']->set([
            "database.connections.$name" => ['driver' => 'sqlite', 'database' => __DIR__."/$name.sqlite"],
            "brume.apps.$name" => ['connection' => $name, 'disk' => $name, 'temp_disk' => $name.'-tmp'],
            "filesystems.disks.$name" => ['driver' => 'local', 'root' => __DIR__."/$name/files"],
            "filesystems.disks.$name-tmp" => ['driver' => 'local', 'root' => __DIR__."/$name/tmp"],
        ]);
    }
});

return $app;
