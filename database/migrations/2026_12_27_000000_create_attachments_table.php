<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->string('attachable_type');
            $table->string('attachable_id', 64);
            $table->string('collection', 64);
            $table->string('disk', 64);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 127)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sha256', 64)->nullable()->index();
            $table->string('uploaded_by', 64)->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->softDeletes()->index();

            $table->index(['attachable_type', 'attachable_id', 'collection']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
    }
};
