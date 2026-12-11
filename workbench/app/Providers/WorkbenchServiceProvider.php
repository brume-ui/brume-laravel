<?php

namespace Workbench\App\Providers;

use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Map\Geocoder;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Support\E2e;
use Workbench\App\Support\FakeGeocoder;

use function Orchestra\Testbench\workbench_path;

/**
 * Turns the workbench into a demo admin (menu, dashboard, 管理員 list, routes via
 * brume.routes.host) when it runs as a dev server. Pest boots this provider too but keeps the
 * package defaults, so it does nothing there.
 */
class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app->runningUnitTests()) {
            return;
        }

        foreach (require workbench_path('config', 'brume.php') as $key => $value) {
            config(["brume.{$key}" => $value]);
        }

        config(['filesystems.disks.brume_demo' => require workbench_path('config', 'filesystems.php')]);

        // `serve` only hands an allow-list of env vars to the PHP server it starts.
        ServeCommand::$passthroughVariables[] = 'WORKBENCH_FRONTEND';
        ServeCommand::$passthroughVariables[] = 'BRUME_FAKE_GEOCODER';
        ServeCommand::$passthroughVariables[] = E2e::FLAG;
    }

    public function boot(): void
    {
        if ($this->app->runningUnitTests()) {
            return;
        }

        // e2e only (e2e/serve.sh sets it, `composer serve` does not): no request may leave the machine.
        if (getenv('BRUME_FAKE_GEOCODER') === '1') {
            $this->useFakeMapServices();
        }

        // 驗證碼示範: a one-character alphabet makes the answer fixed (7777), so the demo and the e2e
        // suite can solve the captcha. Workbench only; the package never touches this config.
        config(['captcha.characters' => ['7'], 'captcha.default.length' => 4]);
        // mews/captcha keeps the expected answer in the default cache store (it calls the Cache facade,
        // there is no store option) between the image and the submit, and the Testbench skeleton's
        // default store (array) forgets it after every request. Side effects of a real store: the
        // login throttle (5 failed attempts per minute) and the 60/min upload throttle become real
        // and survive a restart; e2e/serve.sh clears the cache at startup so reruns begin clean.
        config(['cache.default' => 'file']);

        // 系統管理 → 設定 gets a 商店 tab; the dashboard reads shop.phone.
        Brume::settingsForm(self::shopSettings(...));

        $this->loadTranslationsFrom(workbench_path('lang'), 'workbench');
        // Unnamespaced too, for lang/{zh_TW,zh_CN}/validation.php: Laravel ships English only.
        $this->app['translation.loader']->addPath(workbench_path('lang'));
    }

    /** The 商店 section of the settings page: the developer side of Brume::settingsForm(). Public for the tests. */
    public static function shopSettings(Form $form): void
    {
        $form->section('商店', function (Form $form) {
            $form->text('shop.phone', '客服電話')->rules('nullable|max:20');
            // Agrees with how it is read, Brume::setting('shop.open', true): open until an admin closes it.
            $form->switch('shop.open', '接受訂單')->default(true);
        });
    }

    /**
     * Fixed search results instead of Nominatim, and map tiles from a workbench route instead of
     * OpenStreetMap, so no spec (any page with the Grid 示範 map) contacts either.
     */
    public function useFakeMapServices(): void
    {
        $this->app->bind(Geocoder::class, FakeGeocoder::class);
        config([
            'brume.map.tiles.url' => '/'.trim((string) config('brume.route.prefix', 'admin'), '/').'/_demo/tile/{z}/{x}/{y}.png',
            'brume.map.tiles.attribution' => '示範圖磚',
        ]);
    }
}
