<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_counter_sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->cascadeOnDelete();
            $table->string('sale_no', 40);
            $table->string('payment_method', 16)->default('cash');
            $table->unsignedBigInteger('total_gross_grosze')->default(0);
            $table->json('vat_summary');
            $table->unsignedBigInteger('cost_net_grosze')->default(0);
            $table->unsignedBigInteger('cost_gross_grosze')->default(0);
            $table->foreignId('sold_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('sold_at', 6);
            $table->dateTime('voided_at', 6)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 255)->nullable();
            $table->string('void_idempotency_key', 64)->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'sale_no']);
            $table->unique(['shop_id', 'idempotency_key']);
            $table->unique(['shop_id', 'void_idempotency_key']);
            $table->index(['shop_id', 'sold_at']);
            $table->index(['shop_id', 'location_id', 'sold_at']);
        });

        Schema::create('shop_counter_sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('counter_sale_id')->constrained('shop_counter_sales')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('shop_stock_items')->cascadeOnDelete();
            $table->string('name_snapshot', 255);
            $table->string('variant_snapshot', 120)->default('');
            $table->string('unit_snapshot', 16)->default('pcs');
            $table->unsignedInteger('qty');
            $table->unsignedInteger('unit_price_gross_grosze');
            $table->unsignedBigInteger('line_total_gross_grosze');
            $table->string('vat_rate', 8);
            $table->unsignedBigInteger('cost_net_grosze')->default(0);
            $table->unsignedBigInteger('cost_gross_grosze')->default(0);
            $table->json('batch_allocations')->nullable();
            $table->timestamps();

            $table->index(['counter_sale_id', 'id']);
            $table->index(['stock_item_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_counter_sale_items');
        Schema::dropIfExists('shop_counter_sales');
    }
};
