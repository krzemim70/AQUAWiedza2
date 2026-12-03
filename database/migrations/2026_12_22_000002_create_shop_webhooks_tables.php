<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_webhook_endpoints', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained('shops')->cascadeOnDelete();
            $table->string('url', 512);
            $table->text('signing_secret_encrypted');
            $table->text('previous_secret_encrypted')->nullable();
            $table->dateTime('previous_secret_expires_at', 6)->nullable();
            $table->json('events');
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('consecutive_failures')->default(0);
            $table->dateTime('disabled_at', 6)->nullable();
            $table->string('disabled_reason', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('shop_webhook_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->char('public_id', 30)->unique();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('endpoint_id')->constrained('shop_webhook_endpoints')->cascadeOnDelete();
            $table->string('event_type', 48);
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->unsignedInteger('order_version')->nullable();
            $table->json('payload');
            $table->string('state', 16)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->dateTime('next_attempt_at', 6)->nullable();
            $table->dateTime('delivered_at', 6)->nullable();
            $table->dateTime('created_at', 6);

            $table->unique(['shop_id', 'event_type', 'order_id', 'order_version'], 'shop_wh_del_dedup_uq');
            $table->index(['state', 'next_attempt_at', 'id'], 'shop_wh_del_schedule_idx');
            $table->index(['shop_id', 'id'], 'shop_wh_del_shop_idx');
            $table->index(['created_at', 'id'], 'shop_wh_del_retention_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_webhook_deliveries');
        Schema::dropIfExists('shop_webhook_endpoints');
    }
};
