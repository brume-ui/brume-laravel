<?php

namespace Brume\Permissions;

use Brume\BrumeManager;
use Brume\Grid\Actions\DeleteAction;
use Brume\Grid\GridRouteRegistrar;
use Brume\Http\Middleware\HandleGridEndpoint;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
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

    /** The ability each grid endpoint needs besides view. The action endpoint is decided per action key. */
    private const GRID_ENDPOINTS = [
        'page' => null,
        'options' => null,
        'reorder-items' => null,
        'quick-create' => 'create',
        'cell' => 'update',
        'reorder' => 'update',
        'export' => 'export',
    ];

    /** The ability each resource form route needs besides view. */
    private const FORM_ROUTES = [
        'options' => null,
        'record-options' => null,
        'create' => 'create',
        'store' => 'create',
        'upload' => 'create',
        'edit' => 'update',
        'update' => 'update',
        'record-upload' => 'update',
    ];

    /** @var WeakMap<Request, array<string, list<string>>> */
    private WeakMap $names;

    public function __construct(private BrumeManager $brume)
    {
        $this->names = new WeakMap;
    }

    /**
     * Brume-internal check (route middleware, serializers): a name the catalog does not have is
     * allowed to super admins only, never handed to the project's gates.
     */
    public function allows(?Authenticatable $user, string $name): bool
    {
        if ($user === null || $this->isDisabled($user)) {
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

    /** Forget the names read in this request, after a role or a membership changed. */
    public function flush(): void
    {
        $this->names = new WeakMap;
    }

    /**
     * What a route needs (spec §5.2): null = super admins only (a plain route nobody marked);
     * [] = any signed-in user (the Brume home); otherwise every listed name.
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
            if (($ability = $this->ability($route, $request)) !== null) {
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

    private function isBrumeUser(Authenticatable $user): bool
    {
        $model = config('brume.auth.model');

        return is_string($model) && $user instanceof $model;
    }

    /** The ability a resource / grid / page endpoint needs besides view (spec §5.2). */
    private function ability(Route $route, ?Request $request): ?string
    {
        $form = $route->getAction(self::FORM);
        if (is_string($form)) {
            // An unknown form route: the strictest ability that still makes sense.
            return array_key_exists($form, self::FORM_ROUTES) ? self::FORM_ROUTES[$form] : 'update';
        }

        $endpoint = $route->getAction(GridRouteRegistrar::ACTION_KEY);
        if ($endpoint === 'action') {
            $parameter = GridRouteRegistrar::ENDPOINT_PARAMETERS['action'];
            $request ??= app('request');
            // The action key is a request value: RouteMatched moves it off the route into a request attribute.
            $key = $route->hasParameter($parameter) ? $route->parameter($parameter)
                : ($request->route() === $route ? $request->attributes->get(HandleGridEndpoint::ARGUMENT) : null);

            // The built-in delete needs delete; any other action update (spec §5.2, §5.4).
            return $key === DeleteAction::KEY ? 'delete' : 'update';
        }

        return array_key_exists((string) $endpoint, self::GRID_ENDPOINTS) ? self::GRID_ENDPOINTS[$endpoint] : 'update';
    }
}
