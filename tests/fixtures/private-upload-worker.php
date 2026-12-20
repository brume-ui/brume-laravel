<?php

use Brume\BrumeServiceProvider;
use Brume\Console\CleanUploadsCommand;
use Brume\Form\Drafts;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Models\User;
use Brume\Uploads\TempUpload;
use Brume\Uploads\TempUploads;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

$app = Application::configure(basePath: __DIR__)
    ->withProviders([BrumeServiceProvider::class])
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(fn (Throwable $error) => response($error->getMessage().' at '.$error->getFile().':'.$error->getLine(), $error instanceof HttpExceptionInterface ? $error->getStatusCode() : ($error instanceof ValidationException ? 422 : 500)));
    })
    ->withRouting(using: function () {
        Gate::define('brume.download', fn (User $user, string $disk, string $path) => $disk === 'vault' && $user->avatar === $path && ! is_file(dirname(__DIR__).'/revoked'));
        Route::middleware(StartSession::class)->post('/sales/probe/{action}', function (Request $request, string $action) {
            $guard = Auth::guard(config('brume.auth.guard'));
            if ($action === 'upload') {
                $migrations = dirname((new ReflectionClass(BrumeServiceProvider::class))->getFileName(), 2).'/database/migrations/';
                foreach (['0001_01_01_000000_create_brume_users_table.php', '2026_12_10_000001_create_brume_form_drafts_table.php', '2026_10_29_000000_create_brume_uploads_table.php', '2026_10_31_000001_add_row_context_to_brume_uploads_table.php', '2026_12_21_000002_add_sha256_to_brume_uploads.php'] as $migration) {
                    (require $migrations.$migration)->up();
                }
                foreach ([1, 2] as $id) {
                    DB::table('brume_users')->insert(['id' => $id, 'username' => 'name'.$id, 'password' => 'x', 'name' => 'user']);
                }
                $guard->loginUsingId(1);
            }
            if ($action === 'other') {
                $guard->loginUsingId(2);

                return response('ok');
            }
            $record = $guard->user();
            abort_unless($record, 401);
            $form = Form::make(User::class)->id('files')->forRecord($record)->markResourceForm()->urls(fn () => ['edit' => '/edit'])->steps();
            $form->section('Details', fn ($row) => $row->file('avatar')->accept(['text/plain']));
            $field = $form->fields()['avatar'];
            if ($action === 'upload') {
                return response()->json((new TempUploads)->store($request->file('file'), $form, 'avatar', $field));
            }
            if ($action === 'clean') {
                TempUpload::query()->update(['expires_at' => now()->subMinute()]);
                app(CleanUploadsCommand::class)->handle();

                return response()->json(TempUpload::count());
            }
            $values = ['avatar' => ['token' => $request->input('token')]];
            if ($action === 'renew') {
                Drafts::save($form, $record, $values, 'section-1');

                return response()->json(TempUpload::firstOrFail()->expires_at->toIso8601String());
            }
            if ($action === 'rollback') {
                $form->saved(fn () => throw new RuntimeException('simulated rollback'));
            }
            (new FormSaver)->save($form, $record, Request::create('/', 'PUT', ['values' => $values]));

            return response()->json($field->valueFor($record->fresh()));
        });
    })->create();

$app->afterBootstrapping(LoadConfiguration::class, function ($app) {
    $shared = dirname(__DIR__);
    $app['config']->set([
        'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'app.env' => 'testing',
        'session.driver' => 'file',
        'session.files' => $shared.'/sessions',
        'brume.route.middleware' => [StartSession::class],
        'brume.operation_log.enabled' => false,
        'database.connections.sales' => ['driver' => 'sqlite', 'database' => $shared.'/sales.sqlite'],
        'brume.apps.sales' => ['connection' => 'sales', 'disk' => 'vault', 'temp_disk' => 'pending'],
        'brume.uploads' => ['private_disks' => ['vault', 'pending'], 'safe_extensions' => ['txt']],
        'filesystems.disks.vault' => ['driver' => 'local', 'root' => $shared.'/vault'],
        'filesystems.disks.pending' => ['driver' => 'local', 'root' => $shared.'/pending'],
    ]);
});

return $app;
