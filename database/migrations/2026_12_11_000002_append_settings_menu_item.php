<?php

use Brume\Menu\MenuImporter;
use Brume\Models\MenuItem;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An existing install keeps its stored menu, so 設定 (brume.settings, spec §5.4) is appended under 系統管理, once. An empty
        // table is left alone: it shows the config menu, which lists the page, until `php artisan brume:menu-import` fills it.
        // Never fails the migration: a failure is logged and reported.
        try {
            if (Schema::hasTable('brume_menu') && MenuItem::query()->exists()) {
                app(MenuImporter::class)->appendMissingPackagePages();
            }
        } catch (Throwable $e) {
            Log::warning(__('brume::menu.append_failed', ['message' => $e->getMessage()]));
            report($e);
        }
    }

    public function down(): void
    {
        // The item stays: it may have been moved or renamed since, and removing it would undo the admin's edits.
    }
};
