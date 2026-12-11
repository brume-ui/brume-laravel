<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** On the project's own accounts table (any other brume.auth.table) Brume creates and drops nothing. */
    public function up(): void
    {
        if (config('brume.auth.table', 'brume_users') !== 'brume_users') {
            return;
        }

        Schema::create('brume_users', function (Blueprint $table) {
            $table->id();
            $table->string('username')->unique();
            $table->string('password');
            $table->string('name');
            $table->string('avatar')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (config('brume.auth.table', 'brume_users') !== 'brume_users') {
            return;
        }

        Schema::dropIfExists('brume_users');
    }
};
