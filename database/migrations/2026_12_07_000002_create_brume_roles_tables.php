<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brume_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('brume_role_user', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained('brume_roles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained(config('brume.auth.table', 'brume_users'))->cascadeOnDelete();
            $table->primary(['role_id', 'user_id']);
        });

        Schema::create('brume_role_permissions', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained('brume_roles')->cascadeOnDelete();
            $table->string('permission', 191);
            $table->primary(['role_id', 'permission']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brume_role_permissions');
        Schema::dropIfExists('brume_role_user');
        Schema::dropIfExists('brume_roles');
    }
};
