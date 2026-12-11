<?php

namespace Brume;

use Brume\Contracts\Renderable;
use Brume\OperationLog\OperationLogger;
use Brume\Permissions\Catalog;
use Brume\Permissions\CatalogBuilder;
use Brume\Settings\SettingsStore;
use Closure;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class BrumeManager
{
    /** Version of the @brume-ui/brume-schema contract this package emits. */
    public const SCHEMA_VERSION = '0.4.0';

    private ?Catalog $catalog = null;

    /** @var list<Closure> */
    private array $settingsForms = [];

    public const TOAST_TYPES = ['success', 'error', 'info', 'warning'];

    /**
     * Render a schema-driven page through the generic `brume/page` component.
     */
    public function render(Renderable $page): Response
    {
        return Inertia::render('brume/page', [
            'envelope' => [
                'schemaVersion' => self::SCHEMA_VERSION,
                'page' => $page->toSchema(request()),
            ],
        ]);
    }

    /**
     * Render a hand-written React page.
     */
    public function page(string $component, array $props = []): Response
    {
        return Inertia::render($component, $props);
    }

    /**
     * Show a toast on the next page; shared as `brume.flash` with a fresh id per response.
     */
    public function toast(string $type, string $message): void
    {
        if (! in_array($type, self::TOAST_TYPES, true)) {
            throw new InvalidArgumentException("Toast 類型「{$type}」不存在，請改用 ".implode('、', self::TOAST_TYPES).' 其中之一。');
        }

        session()->flash('brume.flash', ['type' => $type, 'message' => $message]);
    }

    /** The permission catalog, built once per app instance from the registered routes. */
    public function permissions(): Catalog
    {
        return $this->catalog ??= CatalogBuilder::build(Route::getRoutes()->getRoutes());
    }

    /**
     * Add a row to the operation log (spec §7), for writes that do not go through a Brume form or action. Any event name is
     * allowed up to 32 characters (a longer one is cut to 32); see OperationLogger::record() for the $context keys. Never
     * throws.
     */
    public function log(string $event, array $context = []): void
    {
        app(OperationLogger::class)->record($event, $context);
    }

    /** A stored setting by its full dotted key; $default when it is missing, null or ''. Never throws. */
    public function setting(string $key, mixed $default = null): mixed
    {
        return app(SettingsStore::class)->get($key, $default);
    }

    /** @return array<string, mixed> Every stored setting, flat dotted key => value. */
    public function settings(): array
    {
        return app(SettingsStore::class)->all();
    }

    /**
     * Add developer sections to 系統管理 → 設定: fn (Form $form) => $form->section('商店', fn (Form $form) => ...). Field names are
     * the full setting keys (`shop.phone`); the `brume.` prefix is reserved. May be called many times: the closures run in
     * order, after the built-in 後台 section, every time the page's form is built.
     */
    public function settingsForm(Closure $fn): void
    {
        $this->settingsForms[] = $fn;
    }

    /**
     * @internal The closures given to settingsForm(), in order.
     *
     * @return list<Closure>
     */
    public function settingsForms(): array
    {
        return $this->settingsForms;
    }

    /**
     * Prefix a path with the Brume route prefix: url('/') is /admin, url('/users') is /admin/users.
     */
    public function url(string $path = '/'): string
    {
        $prefix = trim((string) config('brume.route.prefix'), '/');

        return '/'.trim($prefix.'/'.ltrim($path, '/'), '/');
    }
}
