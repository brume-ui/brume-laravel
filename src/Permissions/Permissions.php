<?php

namespace Brume\Permissions;

use Brume\BrumeManager;
use Brume\Contracts\BrumeUser;
use Brume\Extensions\Registry;
use Brume\Extensions\RequireExtension;
use Brume\Grid\Actions\Action;
use Brume\Grid\Actions\AddChildAction;
use Brume\Grid\Actions\DeleteAction;
use Brume\Grid\Column;
use Brume\Grid\GridRouteRegistrar;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use LogicException;
use WeakMap;

/**
 * The permission checks (spec §5.4). Bound as a scoped singleton; a user's names are read from the
 * database once per request and never kept across requests, so a role that loses a permission is
 * refused on the very next request.
 */
final class Permissions
{
    /** Route action flag on the Brume home page: any signed-in user may open it. */
    public const HOME = 'brume_home';

    /** Route action key on the resource form routes: create, store, edit, update, upload, options, ... */
    public const FORM = 'brume_resource_form';

    /**
     * The ability each grid endpoint needs besides view. The action and cell endpoints need view
     * only here: ActionRunner checks the action's own requirement once it has found the action (R5),
     * GridEndpointController / CellUpdater the column's (R6).
     */
    private const GRID_ENDPOINTS = [
        'page' => null,
        'action' => null,
        'options' => null,
        'reorder-items' => null,
        'quick-create' => 'create',
        'cell' => null,
        'reorder' => 'update',
        'export' => 'export',
    ];

    /** The ability each resource form route needs besides view. */
    private const FORM_ROUTES = [
        'show' => null,
        'options' => null,
        'record-options' => null,
        'create' => 'create',
        'store' => 'create',
        'upload' => 'create',
        'edit' => 'update',
        'update' => 'update',
        'record-upload' => 'update',
        'step' => 'create',
        'record-step' => 'update',
        'draft-save' => 'create',
        'draft-discard' => 'create',
        'record-draft-save' => 'update',
        'record-draft-discard' => 'update',
    ];

    /** @var WeakMap<Request, array<string, list<string>>> */
    private WeakMap $names;

    /** @var WeakMap<Request, array<string, true>> undeclared-name errors already reported, by message */
    private WeakMap $reported;

    public function __construct(private BrumeManager $brume)
    {
        $this->names = new WeakMap;
        $this->reported = new WeakMap;
    }

    /**
     * Brume-internal check (route middleware, serializers): a name the catalog does not have is
     * allowed to super admins only, never handed to the project's gates.
     */
    public function allows(?Authenticatable $user, string $name): bool
    {
        if ($user === null || ! $this->isBrumeUser($user) || $this->isDisabled($user)) {
            return false;
        }
        if ($this->isSuper($user)) {
            return true;
        }

        return $this->brume->permissions()->has($name) && in_array($name, $this->namesFor($user), true);
    }

    /**
     * Gate::before: disabled users are denied everything; a catalog name is decided here (super
     * admins yes, others by role); anything else is left to the project's gates and policies,
     * super admins included. Users of another model are not Brume's to decide.
     */
    public function gate(Authenticatable $user, string $name): ?bool
    {
        if (! $this->isBrumeUser($user)) {
            return null;
        }
        if ($this->isDisabled($user)) {
            return false;
        }
        if (! $this->brume->permissions()->has($name)) {
            return null;
        }

        return $this->isSuper($user) || in_array($name, $this->namesFor($user), true);
    }

    /**
     * The permission names the user's roles grant, read once per request. Names the catalog no
     * longer has are included here; the checks above ignore them.
     *
     * @return list<string>
     */
    public function namesFor(Authenticatable $user): array
    {
        if (! $this->isBrumeUser($user)) {
            return [];
        }
        $request = app('request');
        $id = (string) $user->getAuthIdentifier();
        $byUser = $this->names[$request] ?? [];

        if (! array_key_exists($id, $byUser)) {
            $byUser[$id] = DB::table('brume_role_permissions')
                ->join('brume_role_user', 'brume_role_user.role_id', '=', 'brume_role_permissions.role_id')
                ->where('brume_role_user.user_id', $user->getAuthIdentifier())
                ->distinct()
                ->orderBy('brume_role_permissions.permission')
                ->pluck('brume_role_permissions.permission')
                ->all();
            $this->names[$request] = $byUser;
        }

        return $byUser[$id];
    }

    /**
     * The catalog names $user may hand on to a role or another admin (spec §5.7): every name for a
     * super admin, the catalog names their roles grant for anyone else, none without a user or for
     * a disabled one. Names the catalog no longer has are never grantable.
     *
     * @return list<string>
     */
    public function grantableBy(?Authenticatable $user): array
    {
        if ($user === null || ! $this->isBrumeUser($user) || $this->isDisabled($user)) {
            return [];
        }
        $catalog = $this->brume->permissions()->names();

        return $this->isSuper($user) ? $catalog : array_values(array_intersect($catalog, $this->namesFor($user)));
    }

    /** Forget the names read in this request, after a role or a membership changed. */
    public function flush(): void
    {
        $this->names = new WeakMap;
    }

    /**
     * What a route needs (spec §5.2): null = super admins only (a plain route nobody marked);
     * [] = any signed-in user (the Brume home); otherwise every listed name. The action and cell
     * endpoints' per-action and per-column requirements are checked by ActionRunner and CellUpdater,
     * which know the action and column; $request is unused since then and kept for callers.
     *
     * @return list<string>|null
     */
    public function requiredFor(Route $route, ?Request $request = null): ?array
    {
        $action = $route->getAction();

        if (($action[self::HOME] ?? false) === true) {
            return [];
        }

        $required = [];
        $key = $this->brume->permissions()->keyForRoute($route);

        if (isset($action[CatalogBuilder::GROUP])) {
            // A resource / grid / page route whose group the catalog does not know (registered after
            // the catalog was built): nothing to check against, so super admins only.
            if ($key === null) {
                return null;
            }

            $required[] = "{$key}.view";
            if (($ability = $this->ability($route)) !== null) {
                $required[] = "{$key}.{$ability}";
            }
        } elseif ($key !== null) {
            $required[] = "{$key}.view";
        }

        $name = $action[CatalogBuilder::PERMISSION] ?? null;
        if (is_string($name) && ($dot = strrpos($name, '.')) !== false) {
            // Every ability implies view (spec §5.1).
            $required[] = substr($name, 0, $dot).'.view';
            $required[] = $name;
        }

        return $required === [] ? null : array_values(array_unique($required));
    }

    /**
     * Whether $user passes what requiredFor() answered, the way brume.authorize decides: disabled
     * never; null super admins only; otherwise every listed name.
     *
     * @param  list<string>|null  $required
     */
    public function permitsRequired(Authenticatable $user, ?array $required): bool
    {
        if (! $this->isBrumeUser($user) || $this->isDisabled($user)) {
            return false;
        }
        if ($required === null) {
            return $this->isSuper($user);
        }
        foreach ($required as $name) {
            if (! $this->allows($user, $name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $user may open the GET page at $url (a menu item's): the route it matches is checked
     * like brume.authorize checks it. External links, urls no route answers (or only the fallback),
     * and routes outside brume.authorize are left alone.
     */
    public function opens(?Authenticatable $user, string $url): bool
    {
        if ($user === null || preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $url)) {
            return true;
        }
        $route = $this->routeFor(Request::create(app('request')->getSchemeAndHttpHost().(parse_url($url, PHP_URL_PATH) ?: '/'), 'GET'));
        if ($route === null || $route->isFallback || ! in_array('brume.authorize', $route->middleware(), true)) {
            return true;
        }

        foreach ($route->middleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, RequireExtension::class.':')
                && ! app(Registry::class)->enabled(explode(':', $middleware, 2)[1])) {
                return false;
            }
        }

        return $this->permitsRequired($user, $this->requiredFor($route));
    }

    /**
     * The GET route $request would reach, in the router's order (fallback routes last), found with
     * matches() only. RouteCollection::match() would also bind() the route, overwriting the shared
     * Route's parameters, which may be the current request's own route.
     */
    private function routeFor(Request $request): ?Route
    {
        try {
            $routes = collect(app('router')->getRoutes()->get('GET'))->partition(fn (Route $route) => ! $route->isFallback);

            return $routes->flatten(1)->first(fn (Route $route) => $route->matches($request));
        } catch (\Throwable) {
            return null;
        }
    }

    /** The signed-in Brume user, or null. */
    public function user(): ?Authenticatable
    {
        return Auth::guard(config('brume.auth.guard'))->user();
    }

    /**
     * Whether $user may use a node: one marked with permission($declared) needs that permission; an
     * unmarked one needs $ability on the route's key (none: anyone signed in). A default the catalog
     * lacks, or a route without a key, leaves it to super admins (R2); a declared name the catalog
     * lacks is a declaration error (see declaredName()).
     */
    public function permits(?Authenticatable $user, ?string $declared, ?string $ability, ?Route $route): bool
    {
        if ($declared !== null) {
            $name = $this->declaredName($declared, $route);

            return $name !== null && $this->allows($user, $name);
        }
        if ($user === null || ! $this->isBrumeUser($user) || $this->isDisabled($user)) {
            return false;
        }
        if ($ability === null) {
            return true;
        }
        $key = $route !== null ? $this->brume->permissions()->keyForRoute($route) : null;

        return $key !== null ? $this->allows($user, "{$key}.{$ability}") : $this->isSuper($user);
    }

    /**
     * What the serializers ask: whether the signed-in user sees a node (see permits()). Without a
     * signed-in Brume user (a schema built outside a Brume request) nothing is left out but a node
     * whose declared name is refused.
     */
    public function shows(?string $declared, ?string $ability = null, ?Request $request = null): bool
    {
        $route = ($request ?? app('request'))->route();
        $route = $route instanceof Route ? $route : null;
        $user = $this->user();

        if ($user === null) {
            return $declared === null || $this->declaredName($declared, $route) !== null;
        }

        return $this->permits($user, $declared, $ability, $route);
    }

    /** Whether the signed-in user sees $node (an Action, Column or widget): only permission() counts here. */
    public function showsNode(object $node, ?Request $request = null): bool
    {
        $declared = method_exists($node, 'requiredPermission') ? $node->requiredPermission() : null;

        return $declared === null || $this->shows($declared, null, $request);
    }

    /**
     * An action's requirement (R5): its permission() if given, else delete for the built-in delete,
     * create for 新增子項, update for any other.
     *
     * @return array{0: ?string, 1: ?string} [declared name, default ability]
     */
    public function actionRequirement(Action $action): array
    {
        if (($declared = $action->requiredPermission()) !== null) {
            return [$declared, null];
        }

        return [null, match (true) {
            $action instanceof DeleteAction => 'delete',
            $action instanceof AddChildAction => 'create',
            default => 'update',
        }];
    }

    public function permitsAction(?Authenticatable $user, Action $action, ?Route $route): bool
    {
        [$declared, $ability] = $this->actionRequirement($action);

        return $this->permits($user, $declared, $ability, $route);
    }

    public function showsAction(Action $action, ?Request $request = null): bool
    {
        [$declared, $ability] = $this->actionRequirement($action);

        return $this->shows($declared, $ability, $request);
    }

    /**
     * An editable column's requirement (R6): its permission() if given, else update. The cell route
     * itself needs only view, so this is the whole rule for both the editor and the save.
     *
     * @return array{0: ?string, 1: ?string} [declared name, default ability]
     */
    public function columnRequirement(Column $column): array
    {
        $declared = $column->requiredPermission();

        return [$declared, $declared === null ? 'update' : null];
    }

    public function permitsColumn(?Authenticatable $user, Column $column, ?Route $route): bool
    {
        [$declared, $ability] = $this->columnRequirement($column);

        return $this->permits($user, $declared, $ability, $route);
    }

    public function showsEditor(Column $column, ?Request $request = null): bool
    {
        [$declared, $ability] = $this->columnRequirement($column);

        return $this->shows($declared, $ability, $request);
    }

    /**
     * The full name of a permission() declaration: relative names get the route's key. A name the
     * catalog lacks (or a relative one on a route without a key) throws in local and testing;
     * elsewhere it is report()ed and null is returned, which every check treats as denied.
     */
    public function declaredName(string $declared, ?Route $route): ?string
    {
        $key = $route !== null ? $this->brume->permissions()->keyForRoute($route) : null;
        $uri = $route !== null ? '/'.ltrim($route->uri(), '/') : '（沒有路由）';

        if (str_contains($declared, '.')) {
            $name = $declared;
        } elseif ($key !== null) {
            $name = "{$key}.{$declared}";
        } else {
            return $this->undeclared(new LogicException("路由「{$uri}」沒有權限 key，相對的權限名稱「{$declared}」無法補上資源 key；請寫完整名稱（例如 orders.{$declared}），或用 ->permissionKey() 讓這個路由成為一個資源。"));
        }

        if ($this->brume->permissions()->has($name)) {
            return $name;
        }

        $ability = substr($name, strrpos($name, '.') + 1);

        return $this->undeclared(new LogicException("路由「{$uri}」上標記的權限「{$name}」不在權限清單裡；請用 #[Permission('{$ability}', '名稱')] 或路由的 ->permissions([...]) 宣告它，或改用已有的權限名稱。"));
    }

    public function isSuper(Authenticatable $user): bool
    {
        if (method_exists($user, 'isSuper')) {
            return (bool) $user->isSuper();
        }

        return $user instanceof Model && (bool) $user->getAttribute('is_super');
    }

    public function isDisabled(Authenticatable $user): bool
    {
        if (method_exists($user, 'isDisabled')) {
            return (bool) $user->isDisabled();
        }

        return $user instanceof Model && $user->getAttribute('disabled_at') !== null;
    }

    /**
     * Whether $user may be signed in to the admin at all: not disabled, and the account model's
     * canAccessBrume() agrees (a customer row of a shared accounts table never may). Checked at login
     * and on every request by Authenticate; isDisabled() alone stays the 管理員 page's 停用 state. Fails
     * closed: a user outside the BrumeUser contract (a guard provider pointed at another model) never may.
     */
    public function mayEnter(Authenticatable $user): bool
    {
        return $this->isBrumeUser($user) && $user instanceof BrumeUser && ! $this->isDisabled($user) && $user->canAccessBrume();
    }

    private function undeclared(LogicException $e): null
    {
        if (app()->environment('local', 'testing')) {
            throw $e;
        }
        // Once per name and request, however many nodes carry it.
        $request = app('request');
        $seen = $this->reported[$request] ?? [];
        if (! isset($seen[$e->getMessage()])) {
            $seen[$e->getMessage()] = true;
            $this->reported[$request] = $seen;
            report($e);
        }

        return null;
    }

    private function isBrumeUser(Authenticatable $user): bool
    {
        $model = config('brume.auth.model');

        return is_string($model) && $user instanceof $model;
    }

    /** The ability a resource / grid / page endpoint needs besides view (spec §5.2). */
    private function ability(Route $route): ?string
    {
        $form = $route->getAction(self::FORM);
        if (is_string($form)) {
            // An unknown form route: the strictest ability that still makes sense.
            return array_key_exists($form, self::FORM_ROUTES) ? self::FORM_ROUTES[$form] : 'update';
        }

        $endpoint = $route->getAction(GridRouteRegistrar::ACTION_KEY);

        return array_key_exists((string) $endpoint, self::GRID_ENDPOINTS) ? self::GRID_ENDPOINTS[$endpoint] : 'update';
    }
}
