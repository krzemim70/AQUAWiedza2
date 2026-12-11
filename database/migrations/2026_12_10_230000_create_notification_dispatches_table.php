<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->string('notification_id', 64)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('topic', 40);
            $table->string('idempotency_key', 128)->nullable();
            $table->boolean('counts_towards_daily_limit')->default(false);
            $table->boolean('quota_consumed')->default(false);
            $table->date('local_date')->nullable();
            $table->unsignedSmallInteger('planned_channels')->default(1);
            $table->string('status', 24)->default('queued');
            $table->string('skip_reason', 64)->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key'], 'notification_dispatches_user_key_unique');
            $table->index(['user_id', 'status']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dispatch_id')->constrained('notification_dispatches')->cascadeOnDelete();
            $table->string('channel', 120);
            $table->string('status', 24);
            $table->string('skip_reason', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['dispatch_id', 'channel'], 'notification_deliveries_dispatch_channel_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_dispatches');
    }
};
