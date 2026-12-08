<?php

use Brume\Menu\MenuImporter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No foreign key on parent_id: hand-edited or half-deleted data may leave orphans, and the menu handles them.
        Schema::create('brume_menu', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable()->index();
            $table->unsignedInteger('order')->nullable();
            $table->string('type', 16);
            $table->string('title');
            $table->string('icon')->nullable();
            $table->string('target', 2048)->nullable();
            $table->string('permission', 191)->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        // Existing installs keep their menu: the config becomes the first rows. Never fails the migration: each warning and a
        // failure are logged (a failure also reported), and an empty table shows the config menu until
        // `php artisan brume:menu-import` fills it.
        try {
            foreach (app(MenuImporter::class)->import() as $warning) {
                Log::warning($warning);
            }
        } catch (Throwable $e) {
            Log::warning(__('brume::menu.import_failed', ['message' => $e->getMessage()]));
            report($e);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('brume_menu');
    }
};
