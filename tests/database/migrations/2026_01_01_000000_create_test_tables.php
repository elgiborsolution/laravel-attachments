<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('tenant_id', 64)->nullable();
        });
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->softDeletes();
        });
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('tenant_id', 64)->nullable();
            $table->string('title');
        });
        Schema::create('docs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('title');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('docs');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('posts');
        Schema::dropIfExists('users');
    }
};
