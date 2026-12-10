<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('notification_preferences') && ! Schema::hasColumn('notification_preferences', 'email_decided_at')) {
            Schema::table('notification_preferences', function (Blueprint $table): void {
                $table->timestamp('email_decided_at')->nullable()->after('push');
            });
        }

        if (! Schema::hasTable('notification_user_settings')) {
            Schema::create('notification_user_settings', function (Blueprint $table): void {
                $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
                $table->boolean('quiet_hours_enabled')->default(true);
                $table->string('quiet_hours_start', 5)->nullable();
                $table->string('quiet_hours_end', 5)->nullable();
                $table->unsignedSmallInteger('daily_limit')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('notification_daily_counts')) {
            Schema::create('notification_daily_counts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->date('local_date');
                $table->unsignedSmallInteger('sent_count')->default(0);
                $table->unsignedSmallInteger('skipped_count')->default(0);
                $table->timestamp('updated_at')->nullable();

                $table->unique(['user_id', 'local_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_daily_counts');
        Schema::dropIfExists('notification_user_settings');

        if (Schema::hasTable('notification_preferences') && Schema::hasColumn('notification_preferences', 'email_decided_at')) {
            Schema::table('notification_preferences', function (Blueprint $table): void {
                $table->dropColumn('email_decided_at');
            });
        }
    }
};
