<?php

namespace Brume\Http\Middleware;

use Brume\BrumeManager;
use Brume\Contracts\BrumeUser;
use Brume\Facades\Brume;
use Brume\Menu\MenuBuilder;
use Brume\Permissions\Permissions;
use Brume\Resource\ResourceRouteRegistrar;
use Brume\Settings\Branding;
use Brume\Support\Assets;
use Brume\Support\LocaleMap;
use Brume\Support\Menu;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleBrumeRequests extends Middleware
{
    /** Cookie the frontend locale switcher writes (zh-TW | en | zh-CN); excluded from encryption. */
    public const LOCALE_COOKIE = 'brume_locale';

    protected $rootView = 'brume::app';

    /** Whether this process already reported an unreadable menu table (reported once, not on every request). */
    private static bool $menuFailureReported = false;

    /** Forget process-wide state, e.g. between tests. */
    public static function flushState(): void
    {
        self::$menuFailureReported = false;
    }

    public function handle(Request $request, Closure $next)
    {
        // Unencrypted, so a client can send anything, including brume_locale[x]=y (an array).
        $cookie = $request->cookie(self::LOCALE_COOKIE);

        app()->setLocale(LocaleMap::resolve(is_string($cookie) ? $cookie : null));

        $vary = [];
        $response = parent::handle($request, function ($request) use ($next, &$vary) {
            $response = $next($request);
            $vary = $response->getVary();

            return $response;
        });
        $response->setVary($vary, false);
        if ($request->route()?->getAction(ResourceRouteRegistrar::ACTION_KEY) !== null) {
            $response->setVary('X-Brume-Form', false);
        }
        $response->headers->set('Vary', implode(', ', array_unique($response->getVary())));

        return $response;
    }

    public function version(Request $request): ?string
    {
        return Assets::version();
    }

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            // Resolved lazily, once per response: after the controller ran (login, toast, ...).
            'brume' => fn () => $this->sharedProps($request),
        ];
    }

    /**
     * The SharedProps shape of @brume-ui/brume-schema.
     *
     * @return array<string, mixed>
     */
    protected function sharedProps(Request $request): array
    {
        // The menu follows the same permissions as the urls (spec §5.4): pages the user cannot open are left out.
        $permissions = app(Permissions::class);
        $user = $permissions->user();
        $menu = $this->menu($permissions, $user);
        $branding = app(Branding::class);

        return [
            'schemaVersion' => BrumeManager::SCHEMA_VERSION,
            'app' => [
                'name' => $branding->name(),
                'logo' => $branding->logoUrl(),
                'locale' => LocaleMap::toFrontend(app()->getLocale()),
                'locales' => array_map(LocaleMap::toFrontend(...), config('brume.locales')),
                'homeUrl' => Brume::url('/'),
                'logoutUrl' => route('brume.logout', absolute: false),
                'layout' => [
                    'menuPosition' => $branding->menuPosition(),
                    'accent' => $branding->accent(),
                    'sidebarCollapsible' => (bool) config('brume.layout.sidebar_collapsible'),
                    'breadcrumbs' => (bool) config('brume.layout.breadcrumbs'),
                ],
            ],
            'auth' => [
                'user' => $this->user(),
            ],
            'menu' => $menu->items(),
            'breadcrumbs' => $menu->breadcrumbs($request->path()),
            // A new id every time, so the same message flashed twice still shows a second toast.
            'flash' => fn () => ($flash = $request->session()->get('brume.flash'))
                ? [...$flash, 'id' => (string) Str::uuid()]
                : null,
        ];
    }

    /**
     * The stored menu for $user. When the table is empty (an import that never ran or failed) or cannot be read (migration
     * not run yet), the config menu filtered by what the user may open; an unreadable table is reported once per process.
     * A guest gets no menu either way.
     */
    private function menu(Permissions $permissions, ?Authenticatable $user): Menu
    {
        if ($user === null) {
            return Menu::fromItems([]);
        }

        try {
            $builder = app(MenuBuilder::class);
            if ($builder->hasRows()) {
                return Menu::fromItems($builder->itemsFor($user));
            }
        } catch (QueryException $e) {
            if (! self::$menuFailureReported) {
                self::$menuFailureReported = true;
                report($e);
            }
        }

        return new Menu(config('brume.menu', []), fn (string $url) => $permissions->opens($user, $url));
    }

    /**
     * Only what the UI needs; never the password hash or remember token.
     *
     * @return array{id: int|string, name: string, username: string, avatar: string|null}|null
     */
    protected function user(): ?array
    {
        $user = Auth::guard(config('brume.auth.guard'))->user();

        if ($user === null) {
            return null;
        }

        // Through the account contract (spec §6.2a), so a project's own accounts table fills the same keys.
        if ($user instanceof BrumeUser) {
            return [
                'id' => $user->getAuthIdentifier(),
                'name' => $user->brumeDisplayName(),
                'username' => $user->brumeLogin(),
                'avatar' => $user->brumeAvatarUrl(),
            ];
        }

        return [
            'id' => $user->getAuthIdentifier(),
            'name' => (string) $user->name,
            'username' => (string) $user->username,
            'avatar' => $user->avatar,
        ];
    }
}
