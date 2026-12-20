<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brume_uploads', fn (Blueprint $table) => $table->char('sha256', 64)->nullable());
    }

    public function down(): void
    {
        Schema::table('brume_uploads', fn (Blueprint $table) => $table->dropColumn('sha256'));
    }
};
