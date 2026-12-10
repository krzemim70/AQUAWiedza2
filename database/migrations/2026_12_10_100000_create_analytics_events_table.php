<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analytics_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_name', 64);
            $table->timestamp('occurred_at');
            $table->string('session_id', 64);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 16);
            $table->string('app_version', 32)->nullable();
            $table->json('properties')->nullable();

            $table->index(['occurred_at', 'channel', 'event_name'], 'analytics_events_funnel_idx');
            $table->index(['event_name', 'occurred_at'], 'analytics_events_event_time_idx');
            $table->index(['user_id', 'occurred_at'], 'analytics_events_user_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analytics_events');
    }
};
