<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('brume.auth.table', 'brume_users');

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->boolean('is_super')->default(false);
            $blueprint->timestamp('disabled_at')->nullable();
        });

        // Upgrade safety: everyone who could sign in before keeps full access.
        DB::table($table)->update(['is_super' => true]);
    }

    public function down(): void
    {
        Schema::table(config('brume.auth.table', 'brume_users'), function (Blueprint $blueprint) {
            $blueprint->dropColumn(['is_super', 'disabled_at']);
        });
    }
};
