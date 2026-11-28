<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// MySQL DDL must precede the per-test RefreshDatabase transaction.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascade_records', function ($t) {
            $t->id();
            $t->string('kind')->nullable();
            $t->boolean('flag')->default(false);
            $t->string('a_text')->nullable();
            $t->string('b_text')->nullable();
            $t->string('c_text')->nullable();
            $t->json('settings')->nullable();
            $t->json('labels')->nullable();
            $t->json('picks')->nullable();
            $t->json('blocks')->nullable();
        });
        Schema::create('cascade_rows', function ($t) {
            $t->id();
            $t->unsignedBigInteger('record_id');
            $t->boolean('flag')->default(false);
            $t->string('kind')->nullable();
            $t->string('a_text')->nullable();
            $t->string('b_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascade_rows');
        Schema::dropIfExists('cascade_records');
    }
};
