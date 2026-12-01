<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_stock_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->cascadeOnDelete();
            $table->string('area', 16)->nullable();
            $table->string('legacy_id', 64)->nullable();
            $table->string('variant', 120)->default('');
            $table->string('variant_key', 120)->default('');
            $table->string('name', 255);
            $table->string('sku', 64)->nullable();
            $table->string('ean', 32)->nullable();
            $table->char('internal_ean13', 13)->nullable()->unique();
            $table->string('unit', 16)->default('pcs');
            $table->string('vat_rate', 8)->default('23');
            $table->unsignedInteger('retail_price_grosze')->default(0);
            $table->unsignedInteger('last_cost_net_grosze')->nullable();
            $table->unsignedInteger('last_cost_gross_grosze')->nullable();
            $table->unsignedInteger('sellable_qty')->default(0);
            $table->unsignedInteger('quarantine_qty')->default(0);
            $table->unsignedInteger('reserved_qty')->default(0);
            $table->unsignedInteger('min_qty')->default(0);
            $table->boolean('tracks_batches')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['shop_id', 'ean']);
            $table->index(['shop_id', 'location_id', 'active']);
            $table->index(['shop_id', 'location_id', 'area', 'legacy_id', 'variant_key'], 'shop_stock_items_catalog_idx');
        });

        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->foreignId('stock_item_id')->nullable()->unique()->after('location_id')->constrained('shop_stock_items')->nullOnDelete();
            $table->string('stock_source', 16)->default('manual')->after('stock_item_id');
            $table->dateTime('stock_synced_at', 6)->nullable()->after('stock_source');

            $table->index(['shop_id', 'stock_source']);
        });

        Schema::table('shop_stock_movements', function (Blueprint $table): void {
            $table->unsignedBigInteger('offer_id')->nullable()->change();
            $table->foreignId('stock_item_id')->nullable()->constrained('shop_stock_items')->nullOnDelete();
            $table->integer('delta_quarantine')->default(0);
            $table->unsignedInteger('quarantine_after')->nullable();
            $table->string('idempotency_key', 64)->nullable();

            $table->unique(['shop_id', 'idempotency_key']);
            $table->index(['stock_item_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('shop_stock_movements', function (Blueprint $table): void {
            $table->dropUnique(['shop_id', 'idempotency_key']);
            $table->dropIndex(['stock_item_id', 'id']);
            $table->dropConstrainedForeignId('stock_item_id');
            $table->dropColumn(['delta_quarantine', 'quarantine_after', 'idempotency_key']);
        });

        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->dropIndex(['shop_id', 'stock_source']);
            $table->dropForeign(['stock_item_id']);
            $table->dropUnique(['stock_item_id']);
            $table->dropColumn(['stock_item_id', 'stock_source', 'stock_synced_at']);
        });

        Schema::dropIfExists('shop_stock_items');
    }
};
