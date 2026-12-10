<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 合作申請: the step form demo (four steps, 公司資料 only for 企業, drafts on).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_applications', function (Blueprint $table) {
            $table->id();
            $table->string('type', 16);
            $table->string('name', 80);
            $table->string('email', 191);
            $table->string('company_name', 120)->nullable();
            $table->string('tax_id', 8)->nullable();
            $table->text('contacts')->nullable();
            $table->string('attachment')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_applications');
    }
};
