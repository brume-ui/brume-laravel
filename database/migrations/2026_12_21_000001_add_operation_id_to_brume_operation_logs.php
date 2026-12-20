<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brume_operation_logs', function (Blueprint $table) {
            $table->string('operation_id', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('brume_operation_logs', function (Blueprint $table) {
            $table->dropUnique(['operation_id']);
            $table->dropColumn('operation_id');
        });
    }
};
