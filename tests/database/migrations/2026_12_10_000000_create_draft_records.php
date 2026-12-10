<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// MySQL DDL must precede the per-test RefreshDatabase transaction.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('draft_records', function ($t) {
            $t->id();
            $t->string('kind')->nullable();
            $t->string('name')->nullable();
            $t->string('pin')->nullable();
            $t->string('locked')->nullable();
            $t->string('company')->nullable();
            $t->string('photo')->nullable();
            $t->json('gallery')->nullable();
            $t->json('meta')->nullable();
            $t->json('blocks')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('draft_records');
    }
};
