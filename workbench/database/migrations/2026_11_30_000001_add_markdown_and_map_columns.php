<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Markdown and map demo on Grid 示範 items: the Markdown text and the two coordinate columns.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('showcase_items', function (Blueprint $table) {
            $table->text('description_md')->nullable();
            // decimal(10,7): the map field's stored form (about 1 cm; values are rounded to 7 digits on read).
            $table->decimal('store_lat', 10, 7)->nullable();
            $table->decimal('store_lng', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('showcase_items', function (Blueprint $table) {
            $table->dropColumn(['description_md', 'store_lat', 'store_lng']);
        });
    }
};
