<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brume_form_drafts', function (Blueprint $table) {
            $table->id();
            $table->string('user_id', 64);
            $table->string('form', 191);
            // '' in create mode: unique indexes do not catch duplicate nulls on MySQL and PostgreSQL.
            $table->string('record_key', 191)->default('');
            $table->string('step', 64);
            $table->json('values');
            $table->timestamps();
            $table->unique(['user_id', 'form', 'record_key']);
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brume_form_drafts');
    }
};
