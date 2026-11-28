<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Structural fields demo on Grid 示範 items: one column per field (JSON for the structured ones).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('showcase_items', function (Blueprint $table) {
            // text, not json: a native JSON column re-orders object keys, and the demo shows pair order.
            $table->text('specs')->nullable();
            $table->json('selling_points')->nullable();
            $table->json('size_chart')->nullable();
            $table->string('shipping_method', 16)->nullable();
            $table->string('delivery_slot', 16)->nullable();
            $table->string('store_chain', 16)->nullable();
            $table->string('pickup_note', 30)->nullable();
            $table->json('related_categories')->nullable();
            $table->json('badges')->nullable();
            $table->string('brand', 100)->nullable();
            $table->string('internal_code', 8)->nullable();
            $table->unsignedTinyInteger('warranty_months')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('showcase_items', function (Blueprint $table) {
            $table->dropColumn(['specs', 'selling_points', 'size_chart', 'shipping_method', 'delivery_slot', 'store_chain', 'pickup_note', 'related_categories', 'badges', 'brand', 'internal_code', 'warranty_months']);
        });
    }
};
