<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// MySQL DDL must precede the per-test RefreshDatabase transaction. JSON and text columns only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('structural_records', function ($t) {
            $t->id();
            $t->string('title')->nullable();
            $t->json('settings')->nullable();
            $t->json('labels')->nullable();
            $t->json('blocks')->nullable();
            $t->text('plain')->nullable();
        });
        Schema::create('structural_rows', function ($t) {
            $t->id();
            $t->unsignedBigInteger('record_id');
            $t->string('name')->nullable();
            $t->json('meta')->nullable();
            $t->json('notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('structural_rows');
        Schema::dropIfExists('structural_records');
    }
};
