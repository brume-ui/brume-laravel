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
        // The project's own accounts table may already have either column.
        $missing = array_values(array_filter(['is_super', 'disabled_at'], fn (string $column) => ! Schema::hasColumn($table, $column)));

        if ($missing !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($missing) {
                if (in_array('is_super', $missing, true)) {
                    $blueprint->boolean('is_super')->default(false);
                }
                if (in_array('disabled_at', $missing, true)) {
                    $blueprint->timestamp('disabled_at')->nullable();
                }
            });
        }

        // Upgrade safety: everyone who could sign in before keeps full access. Only on Brume's own table: the rows
        // of a project's accounts table (customers too) are never made super; brume:user --super picks them.
        if ($table === 'brume_users') {
            DB::table($table)->update(['is_super' => true]);
        }
    }

    /** Leaves a project's own accounts table as it is: its columns may have been there before. */
    public function down(): void
    {
        $table = config('brume.auth.table', 'brume_users');
        if ($table !== 'brume_users') {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) {
            $blueprint->dropColumn(['is_super', 'disabled_at']);
        });
    }
};
