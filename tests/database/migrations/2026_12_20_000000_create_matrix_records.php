<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// MySQL DDL must precede the per-test RefreshDatabase transaction: DDL in a test commits it, and the
// savepoints of the save under test with it, so nothing the matrix expects to roll back would.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('matrix_items', function ($table) {
            $table->id();
            $table->integer('tenant_id')->default(1);
            foreach (['parent_id', 'holder_id', 'recipient_id', 'target_id', 'option_id'] as $column) {
                $table->integer($column)->nullable();
            }
            $table->string('parent_code')->nullable();
            $table->string('target_code')->nullable();
            $table->string('name')->nullable();
            $table->json('payload')->nullable();
            $table->json('picks')->nullable();
            $table->softDeletes();
        });
        // Match both sides of each alternate key, including PostgreSQL's typed JOINs.
        Schema::create('matrix_part_codes', function ($table) {
            $table->integer('container_id');
            $table->string('part_code');
        });
        Schema::create('matrix_container_codes', function ($table) {
            $table->string('container_code');
            $table->integer('part_id');
        });
        Schema::create('matrix_parts', function ($table) {
            $table->integer('container_id');
            $table->integer('part_id');
            $table->json('payload')->nullable();
            $table->json('picks')->nullable();
            $table->primary(['container_id', 'part_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('matrix_parts');
        Schema::dropIfExists('matrix_container_codes');
        Schema::dropIfExists('matrix_part_codes');
        Schema::dropIfExists('matrix_items');
    }
};
