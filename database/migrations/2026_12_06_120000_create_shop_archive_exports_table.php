<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_archive_exports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('state', 16)->default('queued');
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->char('file_sha256', 64)->nullable();
            $table->unsignedSmallInteger('files_count')->default(0);
            $table->unsignedInteger('rows_count')->default(0);
            $table->string('error_message')->nullable();
            $table->dateTime('ready_at', 6)->nullable();
            $table->dateTime('expires_at', 6)->nullable();
            $table->dateTime('downloaded_at', 6)->nullable();
            $table->unsignedInteger('downloads_count')->default(0);
            $table->timestamps(6);

            $table->index(['shop_id', 'created_at']);
            $table->index(['expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_archive_exports');
    }
};
