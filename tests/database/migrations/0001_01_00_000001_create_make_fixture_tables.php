<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Test-only tables behind Brume\Tests\Support\Make\*: an existing table brume:make reads.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('make_suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });

        Schema::create('make_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->comment('品號');
            $table->string('name');
            $table->string('contact_email')->nullable();
            $table->string('website')->nullable();
            $table->string('password')->nullable();
            $table->text('description')->nullable();
            $table->unsignedInteger('stock')->default(0);
            $table->decimal('price', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->string('status')->default('draft');
            $table->date('released_on')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('make_supplier_id')->nullable()->constrained('make_suppliers');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('make_items');
        Schema::dropIfExists('make_suppliers');
    }
};
