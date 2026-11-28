<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// MySQL DDL must precede the per-test RefreshDatabase transaction. JSON and text columns only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('structural_choice_records', function ($t) {
            $t->id();
            $t->string('title')->nullable();
            $t->json('perms')->nullable();
            $t->text('legacy')->nullable();
            $t->json('picks')->nullable();
            $t->string('nick', 40)->nullable();
            $t->json('blocks')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('structural_choice_records');
    }
};
