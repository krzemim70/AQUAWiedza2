<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->string('billing_plan', 32)->nullable();
            $table->dateTime('plan_ends_at', 6)->nullable();
            $table->dateTime('in_stock_suspended_at', 6)->nullable();
            $table->string('in_stock_suspension_reason', 255)->nullable();
            $table->dateTime('in_stock_restored_at', 6)->nullable();
        });

        Schema::create('shop_dpa_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('version', 16);
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('accepted_at', 6);
            $table->unique(['shop_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_dpa_acceptances');

        Schema::table('shops', function (Blueprint $table): void {
            $table->dropColumn([
                'billing_plan',
                'plan_ends_at',
                'in_stock_suspended_at',
                'in_stock_suspension_reason',
                'in_stock_restored_at',
            ]);
        });
    }
};
