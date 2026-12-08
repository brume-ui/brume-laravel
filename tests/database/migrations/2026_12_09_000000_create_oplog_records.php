<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Records for the operation log tests: a form with an api_token field and a repeater of client secrets. */
    public function up(): void
    {
        Schema::create('oplog_records', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('api_token')->nullable();
            $table->json('clients')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('oplog_records');
    }
};
