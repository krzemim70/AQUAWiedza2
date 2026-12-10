<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('pro_trial_started_at')->nullable()->after('fishroom_ends_at');
            $table->timestamp('pro_trial_ends_at')->nullable()->after('pro_trial_started_at');
            $table->timestamp('pro_trial_cancelled_at')->nullable()->after('pro_trial_ends_at');
        });

        Schema::create('assistant_daily_usage', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->date('usage_date');
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_daily_usage');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn([
                'pro_trial_started_at',
                'pro_trial_ends_at',
                'pro_trial_cancelled_at',
            ]);
        });
    }
};
