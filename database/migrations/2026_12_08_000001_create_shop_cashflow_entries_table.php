<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_cashflow_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('shop_locations')->nullOnDelete();
            $table->string('direction', 16);
            $table->string('category', 32);
            $table->unsignedBigInteger('amount_gross_grosze');
            $table->unsignedBigInteger('amount_net_grosze')->nullable();
            $table->string('vat_rate', 8)->nullable();
            $table->json('vat_summary')->nullable();
            $table->date('occurred_on');
            $table->date('due_on')->nullable();
            $table->dateTime('paid_at', 6)->nullable();
            $table->string('source_type', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('description', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'source_type', 'source_id']);
            $table->unique(['shop_id', 'idempotency_key']);
            $table->index(['shop_id', 'occurred_on']);
            $table->index(['shop_id', 'direction', 'occurred_on']);
            $table->index(['shop_id', 'category', 'occurred_on']);
            $table->index(['shop_id', 'paid_at', 'due_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_cashflow_entries');
    }
};
