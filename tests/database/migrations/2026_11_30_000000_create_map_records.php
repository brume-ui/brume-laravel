<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('map_places', function ($t) {
            $t->id();
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->decimal('lat2', 10, 7)->nullable();
            $t->decimal('lng2', 10, 7)->nullable();
            $t->json('blocks')->nullable();
            $t->timestamps();
        });
        Schema::create('map_stops', function ($t) {
            $t->id();
            $t->unsignedBigInteger('place_id');
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('map_stops');
        Schema::dropIfExists('map_places');
    }
};
