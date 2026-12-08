<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** An embeds() object for the operation log tests: password fields nested under a dotted path. */
    public function up(): void
    {
        Schema::table('oplog_records', function (Blueprint $table) {
            $table->json('meta')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('oplog_records', function (Blueprint $table) {
            $table->dropColumn('meta');
        });
    }
};
