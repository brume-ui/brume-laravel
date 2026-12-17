<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brume_extensions', function (Blueprint $table) {
            $table->string('name', 100)->primary();
            $table->unsignedInteger('version');
            $table->boolean('enabled')->default(false);
            $table->json('menu_ids')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brume_extensions');
    }
};
