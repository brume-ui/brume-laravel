<?php

namespace Brume;

use Brume\Console\CleanUploadsCommand;
use Brume\Console\ExtensionCommand;
use Brume\Console\InstallCommand;
use Brume\Console\MakeCommand;
use Brume\Console\MenuImportCommand;
use Brume\Console\PasswordCommand;
use Brume\Console\UserCommand;
use Brume\Contracts\BrumeUser;
use Brume\Extensions\Registry;
use Brume\Grid\GridRouteRegistrar;
use Brume\Html\HtmlSanitizer;
use Brume\Http\Controllers\NotFoundController;
use Brume\Http\Middleware\Authenticate;
use Brume\Http\Middleware\Authorize;
use Brume\Http\Middleware\HandleBrumeRequests;
use Brume\Http\Middleware\HandleGridEndpoint;
use Brume\Http\Middleware\RedirectIfAuthenticated;
use Brume\Map\Geocoder;
use Brume\Map\NominatimGeocoder;
use Brume\Menu\MenuBuilder;
use Brume\Menu\MenuPages;
use Brume\Models\OperationLog;
use Brume\OperationLog\OperationLogger;
use Brume\Permissions\CatalogBuilder;
use Brume\Permissions\Permissions;
use Brume\Permissions\RouteMeta;
use Brume\Resource\ResourceRouteRegistrar;
use Brume\Settings\Branding;
use Brume\Settings\SettingsStore;
use Brume\Support\AppProfile;
use Brume\Support\Assets;
use Brume\Support\Color;
use Brume\Uploads\Support\UploadTransactions;
use Closure;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Inertia\ServiceProvider as InertiaServiceProvider;
use LogicException;
use RuntimeException;

class BrumeServiceProvider extends ServiceProvider
{
    /** Primary buttons put white text on the accent, so it needs WCAG AA for normal text. */
    public const MIN_ACCENT_CONTRAST = 4.5;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/brume.php', 'brume');

        AppProfile::apply($this->app['config']);
        $this->app->singleton(BrumeManager::class);
        $this->app->singleton(UploadTransactions::class);
        $this->app->singleton(OperationLogger::class);
        $this->app->scoped(SettingsStore::class);
        $this->app->scoped(Branding::class);
        // Scoped: labels are translated, and the request locale can change between requests (a long-lived worker).
        $this->app->scoped(MenuPages::class, fn () => new MenuPages);
        $this->app->scoped(MenuBuilder::class);
        // Scoped: a user's permission names are read once per request, never kept across requests.
        $this->app->scoped(Permissions::class);
        // bindIf: a host that binds its own Geocoder, before or after this provider, keeps it.
        $this->app->bindIf(Geocoder::class, NominatimGeocoder::class);
        $this->app->singleton(HtmlSanitizer::class, fn ($app) => new HtmlSanitizer($app['config']->get('brume.html', [])));

        // Brume cannot work without Inertia; register it even when package discovery is off.
        $this->app->register(InertiaServiceProvider::class);

        $this->registerGuard();

        $this->registerGridRoutes();
        $this->registerPermissionMacros();
    }

    public function boot(): void
    {
        $this->ensureAccountContract();
        $this->ensureValidAccent();

        if ($this->app->environment('local')) {
            $this->ensureAccentContrast();
        }

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();

            $this->commands([
                ExtensionCommand::class,
                InstallCommand::class,
                UserCommand::class,
                PasswordCommand::class,
                CleanUploadsCommand::class,
                MenuImportCommand::class,
                MakeCommand::class,
            ]);
        }

        if (config('brume.uploads.schedule_cleanup', true)) {
            $this->callAfterResolving(Schedule::class, function ($schedule) {
                $schedule->command('brume:uploads:clean')->hourly();
            });
        }

        // Read when the schedule is built, so turning it off in config needs no re-registration.
        $this->callAfterResolving(Schedule::class, function ($schedule) {
            if (config('brume.operation_log.schedule_prune', true)) {
                $schedule->command('model:prune', ['--model' => [OperationLog::class]])->daily();
            }
        });

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'brume');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'brume');

        // The frontend writes this cookie with document.cookie, so it is never encrypted.
        EncryptCookies::except([HandleBrumeRequests::LOCALE_COOKIE]);

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('brume.auth', Authenticate::class);
        $router->aliasMiddleware('brume.guest', RedirectIfAuthenticated::class);
        $router->aliasMiddleware('brume.authorize', Authorize::class);

        // The one entry point for permission checks (spec §5.4): $user->can('orders.refund'), @can, can: middleware.
        Gate::before(fn ($user, string $ability) => $user instanceof Authenticatable
            ? $this->app->make(Permissions::class)->gate($user, $ability)
            : null);

        // Before any middleware, so a Route::brumeGrid endpoint keeps working when a host test
        // disables middleware (withoutMiddleware()).
        $this->app['events']->listen(
            RouteMatched::class,
            function (RouteMatched $event) {
                HandleGridEndpoint::takeArgument($event->route, $event->request);
                ResourceRouteRegistrar::takeArgument($event->route, $event->request);
            },
        );

        $this->registerRoutes();
    }

    /**
     * Destinations are resolved against the current base path, so calling this again after
     * the base path changed points every tag at the new project.
     */
    public function registerPublishing(): void
    {
        $this->publishes([
            __DIR__.'/../config/brume.php' => config_path('brume.php'),
        ], 'brume-config');

        $this->publishes([
            __DIR__.'/../stubs/routes/brume.php' => base_path('routes/brume.php'),
        ], 'brume-routes');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'brume-migrations');

        $this->publishes([
            __DIR__.'/../dist' => public_path(Assets::PUBLISH_DIR),
        ], 'brume-assets');
    }

    /**
     * Route::brumeGrid('orders', OrderController::class): the list page and its `_brume` endpoints.
     */
    protected function registerGridRoutes(): void
    {
        Router::macro('brumeResource', function (string $uri, string $controller): ResourceRouteRegistrar {
            return (new ResourceRouteRegistrar($this))->register($uri, $controller);
        });
        Router::macro('brumeGrid', function (string $uri, string|array|Closure $action): GridRouteRegistrar {
            /** @var Router $this */
            return (new GridRouteRegistrar($this))->register($uri, $action);
        });
        // The same routes as brumeGrid; the action returns a Page, whose embedded Grid answers the endpoints.
        Router::macro('brumePage', function (string $uri, string|array|Closure $action): GridRouteRegistrar {
            /** @var Router $this */
            return (new GridRouteRegistrar($this))->register($uri, $action);
        });
    }

    /**
     * Brume's own Route macros, created once per process: registering them again (a second boot in
     * tests) is told apart from another package's macro of the same name.
     *
     * @var array<string, Closure>|null
     */
    private static ?array $routeMacros = null;

    /**
     * Route::get('reports', ...)->permissionKey('reports')->label('報表') and ->brumePermission('reports.export'):
     * the plain-route side of the permission catalog. The metadata is plain strings, so route:cache keeps it.
     * Not `permission()`: spatie/laravel-permission registers a Route macro by that name. A macro of the same
     * name already registered by someone else is refused, since one of the two would silently win.
     */
    protected function registerPermissionMacros(): void
    {
        self::$routeMacros ??= [
            'brumePermission' => function (string $name) {
                /** @var RoutingRoute $this */
                RouteMeta::set([$this], [CatalogBuilder::PERMISSION => $name]);

                return $this;
            },
            'permissionKey' => function (string $key) {
                /** @var RoutingRoute $this */
                RouteMeta::set([$this], [CatalogBuilder::KEY => $key]);

                return $this;
            },
            'label' => function (string $label) {
                /** @var RoutingRoute $this */
                RouteMeta::set([$this], [CatalogBuilder::LABEL => $label]);

                return $this;
            },
        ];
        $registered = Closure::bind(fn () => static::$macros, null, RoutingRoute::class)();

        foreach (self::$routeMacros as $name => $macro) {
            if (RoutingRoute::hasMacro($name) && ($registered[$name] ?? null) !== $macro) {
                throw new LogicException("Route 巨集「{$name}」已經被其他套件或程式碼註冊（Route::macro('{$name}', ...)），和 Brume 標記一般路由權限的同名巨集衝突，兩者只有一個會生效。請移除另一個 Route::macro('{$name}') 的註冊，或不要同時安裝這兩個套件。");
            }
            RoutingRoute::macro($name, $macro);
        }
    }

    /**
     * Register the brume guard and user provider so projects do not have to edit config/auth.php.
     * Existing entries (e.g. a project overriding the guard) are left untouched.
     */
    protected function registerGuard(): void
    {
        $guard = config('brume.auth.guard');

        if (config("auth.guards.{$guard}") === null) {
            config(["auth.guards.{$guard}" => [
                'driver' => 'session',
                'provider' => $guard,
            ]]);
        }

        if (config("auth.providers.{$guard}") === null) {
            config(["auth.providers.{$guard}" => [
                'driver' => 'eloquent',
                'model' => config('brume.auth.model'),
            ]]);
        }
    }

    /** Brume reads accounts only through BrumeUser (spec §6.2), so a model without it fails at boot, not on a login. */
    protected function ensureAccountContract(): void
    {
        $model = config('brume.auth.model');

        if (! is_string($model) || ! is_a($model, BrumeUser::class, true)) {
            throw new LogicException(sprintf(
                'brume.auth.model（%s）沒有實作 Brume\Contracts\BrumeUser。請在 model 加上 `use Brume\Models\Concerns\BrumeAccount;` 並 `implements BrumeUser`。',
                is_string($model) ? $model : get_debug_type($model),
            ));
        }
    }

    /**
     * The accent is written into an inline style, so only #rgb / #rrggbb is allowed. Local fails
     * loudly; other environments log and fall back to the default instead of breaking the panel.
     */
    protected function ensureValidAccent(): void
    {
        $accent = config('brume.layout.accent');

        if (Color::isHex($accent)) {
            return;
        }

        $message = sprintf(
            'Brume 主色「%s」不是有效的色碼。請在 config/brume.php 的 layout.accent 使用 #rrggbb 或 #rgb 格式，例如 %s。',
            is_scalar($accent) ? $accent : get_debug_type($accent),
            Color::DEFAULT_ACCENT,
        );

        if ($this->app->environment('local')) {
            throw new RuntimeException($message);
        }

        Log::warning($message.' 目前先改用預設主色 '.Color::DEFAULT_ACCENT.'。');
        config(['brume.layout.accent' => Color::DEFAULT_ACCENT]);
    }

    protected function ensureAccentContrast(): void
    {
        $accent = config('brume.layout.accent');
        $contrast = Color::contrast('#ffffff', $accent);

        if ($contrast < self::MIN_ACCENT_CONTRAST) {
            throw new RuntimeException(sprintf(
                'Brume 主色 %s 和白色文字的對比只有 %.2f:1，主要按鈕的文字至少需要 %.1f:1。請在 config/brume.php 的 layout.accent 換一個更深的顏色。',
                $accent,
                $contrast,
                self::MIN_ACCENT_CONTRAST,
            ));
        }
    }

    protected function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::group([
            'prefix' => config('brume.route.prefix'),
            'domain' => config('brume.route.domain'),
            'middleware' => [...config('brume.route.middleware'), HandleBrumeRequests::class],
        ], function () {
            $this->loadRoutesFrom(__DIR__.'/../routes/brume.php');

            if (is_string($project = config('brume.routes.host')) && file_exists($project)) {
                Route::middleware(['brume.auth', 'brume.authorize'])->group($project);
            }

            app(Registry::class)->routes();

            // Last, after the project's routes: an unknown path under the prefix (GET) answers
            // the styled 404 page to a signed-in user; a guest is sent to the login page. Another
            // method on an unknown path answers 405, because this fallback route is GET only.
            // Without a prefix (and without a domain of its own) the fallback would take over every
            // unknown path of the app and send guests to the admin login, so it is left to Laravel.
            if (trim((string) config('brume.route.prefix'), '/') !== '' || filled(config('brume.route.domain'))) {
                Route::fallback(NotFoundController::class)->middleware('brume.auth');
            }
        });
    }
}
