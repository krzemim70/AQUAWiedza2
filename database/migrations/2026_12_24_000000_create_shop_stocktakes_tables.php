<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_stocktakes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('shop_locations')->nullOnDelete();
            $table->string('name', 120);
            $table->string('state', 16)->default('open');
            $table->unsignedBigInteger('open_shop_id')->nullable()->unique();
            $table->date('stocktake_date');
            $table->string('scope_type', 16)->default('all');
            $table->json('scope_categories')->nullable();
            $table->dateTime('snapshot_at', 6);
            $table->unsignedBigInteger('snapshot_last_movement_id')->default(0);
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('opened_at', 6);
            $table->dateTime('closed_at', 6)->nullable();
            $table->dateTime('cancelled_at', 6)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('idempotency_key', 64)->nullable();
            $table->string('close_idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'idempotency_key'], 'shop_stocktakes_shop_idempotency_uq');
            $table->unique(['shop_id', 'close_idempotency_key'], 'shop_stocktakes_shop_close_idempotency_uq');
            $table->index(['shop_id', 'state'], 'shop_stocktakes_shop_state_ix');
            $table->index(['shop_id', 'stocktake_date'], 'shop_stocktakes_shop_date_ix');
        });

        Schema::create('shop_stocktake_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('stocktake_id')->constrained('shop_stocktakes')->cascadeOnDelete();
            $table->foreignId('stock_item_id')->constrained('shop_stock_items')->cascadeOnDelete();
            $table->unsignedInteger('expected_qty')->default(0);
            $table->unsignedInteger('counted_qty')->nullable();
            $table->integer('movements_qty')->default(0);
            $table->integer('diff_qty')->default(0);
            $table->unsignedBigInteger('unit_cost_net_grosze')->default(0);
            $table->unsignedBigInteger('valuation_net_grosze')->default(0);
            $table->string('note', 255)->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('counted_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['stocktake_id', 'stock_item_id'], 'shop_stocktake_lines_stocktake_item_uq');
            $table->index(['stocktake_id', 'counted_qty'], 'shop_stocktake_lines_counted_ix');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_stocktake_lines');
        Schema::dropIfExists('shop_stocktakes');
    }
};
