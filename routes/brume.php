<?php

// Routes built into the package. They are loaded inside the Brume route group
// (prefix, domain and middleware from config/brume.php, plus HandleBrumeRequests).
// Project-specific admin routes live in the project's own routes/brume.php,
// loaded in the same group behind brume.auth and brume.authorize.

use Brume\Admin\MenuResource;
use Brume\Admin\OperationLogPage;
use Brume\Admin\RoleResource;
use Brume\Admin\UserResource;
use Brume\Http\Controllers\AuthController;
use Brume\Http\Controllers\CaptchaController;
use Brume\Map\GeocodeController;
use Brume\Permissions\CatalogBuilder;
use Brume\Permissions\Permissions;
use Brume\Permissions\RouteMeta;
use Brume\Settings\SettingsPage;
use Brume\Uploads\UploadController;
use Illuminate\Support\Facades\Route;

Route::name('brume.')->group(function () {
    Route::middleware('brume.guest')->group(function () {
        Route::get('login', [AuthController::class, 'show'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->name('login.attempt');
    });

    Route::middleware('brume.auth')->group(function () {
        Route::get('_brume/uploads/private/download', [UploadController::class, 'download'])->name('uploads.download');
        Route::get('_brume/uploads/{token}', [UploadController::class, 'preview'])->name('uploads.preview');
        Route::get('_brume/captcha/{config?}', [CaptchaController::class, 'show'])->where('config', '[A-Za-z0-9_]{1,32}')->name('captcha');
        Route::get('_brume/geocode', GeocodeController::class)->middleware('throttle:30,1')->name('geocode');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        // Any signed-in user may open the home page (Permissions::requiredFor answers []).
        RouteMeta::set([Route::get('/', config('brume.home'))->name('home')], [Permissions::HOME => true]);
    });

    // The built-in 管理員, 角色 (spec §5.7) and 選單 (spec §6) pages. Unlike the routes above they are checked like
    // any resource: brumeResource adds brume.auth and brume.authorize, and the reserved brume.* keys
    // make them grantable to a role (super admins only until then). The labels are
    // translation keys, read in the request's locale when the catalog is (route:cache keeps the string).
    Route::brumeResource('auth/users', UserResource::class)->package()->permissionKey('brume.users')->label('brume::menu.users');
    Route::brumeResource('auth/roles', RoleResource::class)->package()->permissionKey('brume.roles')->label('brume::menu.roles');
    Route::brumeResource('auth/menu', MenuResource::class)->package()->permissionKey('brume.menu')->label('brume::menu.menu');
    // 操作紀錄 (spec §7): a grid without create, edit or delete, so view is its only ability. brumeGrid adds no middleware of
    // its own, so the checks brumeResource adds are named here (they reach the `_brume` endpoints too).
    Route::brumeGrid('auth/logs', OperationLogPage::class)->middleware(['brume.auth', 'brume.authorize'])->name('auth.logs.index')
        ->package()->permissionKey('brume.logs')->label('brume::menu.logs');

    // 設定 (spec §5.4): plain routes on the reserved brume.settings key. The page carries the key, so it needs view and is
    // listed in the menu; the save and the upload declare brume.settings.update, which gives the key exactly view and update.
    Route::middleware(['brume.auth', 'brume.authorize'])->group(function () {
        $edit = Route::get('auth/settings', [SettingsPage::class, 'edit'])->name('settings.edit')->label('brume::menu.settings');
        $update = Route::put('auth/settings', [SettingsPage::class, 'update'])->name('settings.update');
        $upload = Route::post('auth/settings/upload', [SettingsPage::class, 'upload'])->name('settings.upload');
        RouteMeta::set([$edit, $update, $upload], [CatalogBuilder::PACKAGE => true, CatalogBuilder::KEY => 'brume.settings']);
        RouteMeta::set([$update, $upload], [CatalogBuilder::PERMISSION => 'brume.settings.update']);
    });
});
