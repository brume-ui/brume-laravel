<?php

use Brume\Http\Controllers\DashboardController;
use Brume\Models\Role;
use Brume\Models\User;

return [
    'app' => env('BRUME_APP'),
    'apps' => [],
    'extensions' => [],

    'name' => env('BRUME_NAME', 'Brume'),

    'route' => [
        'prefix' => 'admin',
        'domain' => null,
        'middleware' => ['web'],
    ],

    'auth' => [
        'guard' => 'brume',
        // Opt in to retaining specific independent host logins when the admin session ends.
        'preserve_session_guards' => [],
        'model' => User::class,
        'table' => 'brume_users',
        'role_model' => Role::class,
        // The column admins sign in with; 'email' asks for an email address on the login page. A column other than
        // 'username' needs your own accounts table: brume_users has no email column.
        'username' => 'username',
    ],

    // 'precompiled' | 'vite'
    'frontend' => [
        'mode' => env('BRUME_FRONTEND', 'precompiled'),
    ],

    'layout' => [
        'menu_position' => 'side',
        'accent' => '#0e7490',
        'sidebar_collapsible' => true,
        'breadcrumbs' => true,
    ],

    'uploads' => [
        // null inspects the default connection; add and migrate every other upload model connection.
        'connections' => null,
        'disk' => env('BRUME_UPLOAD_DISK', 'public'),
        'temp_disk' => env('BRUME_UPLOAD_TEMP_DISK', 'local'),
        'private_disks' => [],
        // Longest side (px) accepted for rich text editor images; null disables the cap.
        'max_image_dimension' => 12000,
        'temp_ttl' => 1440,
        'max_size' => 10240,
        'schedule_cleanup' => true,
        'safe_extensions' => ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf', 'txt', 'csv', 'zip', 'gz', 'tar', '7z', 'rar', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'mp3', 'mp4', 'wav', 'ogg', 'webm'],
    ],

    // The `map` form field. Leaflet (default) loads tiles from `tiles.url` in the admin's browser and searches
    // addresses through the geocode route; Google needs a Maps JavaScript API key (it is sent to the browser).
    'map' => [
        'provider' => 'leaflet', // 'leaflet' | 'google'
        'tiles' => [
            'url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'attribution' => '© OpenStreetMap contributors',
            'max_zoom' => 19,
        ],
        'google' => [
            'key' => env('BRUME_GOOGLE_MAPS_KEY'),
            'map_id' => env('BRUME_GOOGLE_MAPS_MAP_ID'),
        ],
        // Shown while the field is empty (Taipei).
        'center' => ['lat' => 25.0339, 'lng' => 121.5645],
        'zoom' => 15,
        // Address search for Leaflet maps, run on the server (never by the browser). Nominatim's usage policy
        // applies: an identifying user_agent, at most one request per second (enforced), no autocomplete.
        'geocoder' => [
            'url' => 'https://nominatim.openstreetmap.org/search',
            'user_agent' => env('BRUME_GEOCODER_USER_AGENT', 'Brume admin panel ('.env('APP_URL', 'set BRUME_GEOCODER_USER_AGENT').')'),
            // e.g. ['tw'] to prefer results in those countries; null = everywhere.
            'country_codes' => null,
            'timeout' => 5,
            'cache_ttl' => 86400,
        ],
    ],

    // Rich text whitelist (HTMLPurifier). Applied when a rich text value is saved and before it is sent to the browser.
    'html' => [
        // true keeps style="position:fixed" (blocks pinned over the whole page).
        'allow_fixed' => false,
        // null allows any class; a list keeps only those classes.
        'allowed_classes' => null,
        // iframe src must match; null allows no iframe at all. The default accepts YouTube /embed/<11-char id> only.
        'iframe_regexp' => '%^(?:https?:)?//(?:www\.)?youtube(?:-nocookie)?\.com/embed/(?!(?i:videoseries))[A-Za-z0-9_-]{11}(?:[?#][^\s"<>]*)?\z%',
        // Input refused before HTMLPurifier processes it (HtmlRejected; validate with HtmlSanitizer::limitViolation()).
        // null disables any of them. All but the first are measured on the tree libxml parses.
        // Bytes of the input; cleaning may also not produce more than 4 times this (formatting tags are
        // repeated, with their attributes, inside every block they wrap). Memory grows with it.
        'max_bytes' => 300_000,
        // Element nesting depth, as parsed (tags the parser closes itself, like <li> and <p>, do not add up).
        // Up to 253 a too-deep document is refused within milliseconds; above that (or null) the parser
        // has to read all of it first, which can take seconds on hostile input.
        'max_depth' => 250,
        // Elements HTMLPurifier would produce (at least the count as parsed). Memory grows with it (see the README).
        'max_elements' => 20_000,
        // Longest single attribute value, in bytes as parsed. A tag may also not hold more than
        // max_attribute_bytes / 8 words (attribute names and the words in their values).
        'max_attribute_bytes' => 8_192,
        // Most classes on one element.
        'max_classes' => 200,
        // Extra values refused for id, input[name] and label[for], added to HtmlSanitizer::RESERVED_NAMES. 'prefix*' matches a prefix.
        'reserved_names' => [],
        // null = storage_path('framework/cache/brume-htmlpurifier'), created on demand; false = no cache.
        'cache_path' => null,
        // callable(HTMLPurifier_Config): void, runs after Brume's settings and before the definition is built.
        // The cached definition is keyed on the hook's source file and lines. If its behaviour depends on
        // anything else (closure `use` variables, env, database), set cache_path to false or change
        // configure_version whenever that behaviour changes.
        'configure' => null,
        'configure_version' => null,
    ],

    // Step form drafts (存草稿 and every 下一步 of a form with steps()), one per user, form and record.
    'form_drafts' => [
        // Days a step form draft is kept since its last save; pruned by brume:uploads:clean, on every uploads connection.
        'retention_days' => 30,
        // Largest draft accepted, in bytes of its JSON-encoded values.
        'max_bytes' => 1048576,
    ],

    // Writes that change data (sign-in, forms, actions, cells, reorder, export) are logged and listed at /auth/logs.
    'operation_log' => [
        // false writes nothing; rows already written stay listed.
        'enabled' => true,
        // Days a row is kept; null or 0 keeps rows forever. Pruned daily by model:prune (needs `schedule:run`).
        'retention_days' => 180,
        // Exact key names stored as "***", at any depth, besides any key containing password, token or secret.
        'mask' => [],
        // false leaves model:prune to your own schedule.
        'schedule_prune' => true,
    ],

    'settings' => [
        // Cache store for the settings map (key brume:settings:v1); null uses the app's default store.
        'cache_store' => null,
    ],

    'locale' => 'zh_TW',
    'locales' => ['zh_TW', 'en', 'zh_CN'],

    'home' => DashboardController::class,

    'routes' => [
        // The project's admin routes, loaded inside the Brume group (prefix, middleware, brume.auth).
        'host' => base_path('routes/brume.php'),
    ],

    // url is relative to route.prefix
    'menu' => [
        ['title' => 'brume::menu.dashboard', 'icon' => 'layout-dashboard', 'url' => '/'],
        // The built-in pages (routes brume.auth.users.*, brume.auth.roles.*, brume.auth.menu.*, brume.auth.logs.*, brume.settings.*).
        ['title' => 'brume::menu.system', 'icon' => 'settings', 'children' => [
            ['title' => 'brume::menu.users', 'icon' => 'users', 'url' => '/auth/users'],
            ['title' => 'brume::menu.roles', 'icon' => 'shield', 'url' => '/auth/roles'],
            ['title' => 'brume::menu.menu', 'icon' => 'list-tree', 'url' => '/auth/menu'],
            ['title' => 'brume::menu.logs', 'icon' => 'history', 'url' => '/auth/logs'],
            ['title' => 'brume::menu.settings', 'icon' => 'sliders-horizontal', 'url' => '/auth/settings'],
        ]],
    ],
];
