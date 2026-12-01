<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('name', 255);
            $table->char('nip', 10)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->unsignedSmallInteger('default_payment_days')->default(14);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['shop_id', 'active']);
            $table->index(['shop_id', 'nip']);
        });

        Schema::create('shop_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('shop_suppliers')->nullOnDelete();
            $table->string('doc_number', 80);
            $table->string('ksef_ref', 80)->nullable();
            $table->date('issued_on');
            $table->dateTime('received_at', 6);
            $table->date('due_on')->nullable();
            $table->dateTime('paid_at', 6)->nullable();
            $table->unsignedBigInteger('total_net_grosze')->default(0);
            $table->unsignedBigInteger('total_gross_grosze')->default(0);
            $table->string('source', 16)->default('manual');
            $table->string('note', 255)->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'idempotency_key']);
            $table->index(['shop_id', 'received_at']);
            $table->index(['shop_id', 'due_on']);
        });

        Schema::create('shop_delivery_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('shop_deliveries')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('shop_stock_items')->cascadeOnDelete();
            $table->unsignedInteger('qty');
            $table->unsignedInteger('unit_cost_net_grosze');
            $table->unsignedInteger('unit_cost_gross_grosze');
            $table->string('vat_rate', 8)->default('23');
            $table->date('expires_at')->nullable();
            $table->boolean('to_quarantine')->default(false);
            $table->string('batch_code', 64)->nullable();
            $table->string('origin_doc_ref', 120)->nullable();
            $table->unsignedInteger('retail_price_grosze')->nullable();
            $table->timestamps();

            $table->index(['delivery_id', 'id']);
            $table->index(['stock_item_id', 'id']);
        });

        Schema::create('shop_stock_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('shop_stock_items')->cascadeOnDelete();
            $table->foreignId('delivery_item_id')->nullable()->constrained('shop_delivery_items')->nullOnDelete();
            $table->string('batch_code', 64)->nullable();
            $table->string('origin_doc_ref', 120)->nullable();
            $table->dateTime('received_at', 6);
            $table->date('expires_at')->nullable();
            $table->unsignedInteger('initial_qty');
            $table->unsignedInteger('remaining_sellable_qty')->default(0);
            $table->unsignedInteger('remaining_quarantine_qty')->default(0);
            $table->unsignedInteger('unit_cost_net_grosze')->default(0);
            $table->unsignedInteger('unit_cost_gross_grosze')->default(0);
            $table->timestamps();

            $table->index(['stock_item_id', 'expires_at', 'id']);
            $table->index(['shop_id', 'expires_at']);
            $table->index(['delivery_item_id']);
        });

        Schema::create('shop_stock_losses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('shop_orders')->nullOnDelete();
            $table->string('protocol_no', 40)->nullable();
            $table->dateTime('protocol_generated_at', 6)->nullable();
            $table->foreignId('stock_item_id')->constrained('shop_stock_items')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('shop_stock_batches')->nullOnDelete();
            $table->string('source_pool', 16);
            $table->unsignedInteger('qty');
            $table->string('reason_code', 32);
            $table->string('note', 255)->nullable();
            $table->string('disposal_note', 255)->nullable();
            $table->unsignedInteger('unit_cost_net_grosze')->default(0);
            $table->unsignedBigInteger('total_cost_net_grosze')->default(0);
            $table->json('batch_allocations')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('occurred_at', 6);
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'idempotency_key']);
            $table->index(['shop_id', 'occurred_at']);
            $table->index(['shop_id', 'protocol_no']);
            $table->index(['stock_item_id', 'occurred_at']);
            $table->index(['order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_stock_losses');
        Schema::dropIfExists('shop_stock_batches');
        Schema::dropIfExists('shop_delivery_items');
        Schema::dropIfExists('shop_deliveries');
        Schema::dropIfExists('shop_suppliers');
    }
};
