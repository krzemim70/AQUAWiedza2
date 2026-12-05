<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_supplier_item_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('shop_suppliers')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->cascadeOnDelete();
            $table->string('supplier_item_name', 255);
            $table->string('supplier_item_name_key', 255);
            $table->foreignId('stock_item_id')->constrained('shop_stock_items')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(
                ['shop_id', 'supplier_id', 'location_id', 'supplier_item_name_key'],
                'shop_supplier_item_mappings_uq',
            );
            $table->index(['shop_id', 'supplier_id'], 'shop_supplier_item_mappings_shop_supplier_ix');
        });

        Schema::table('shop_deliveries', function (Blueprint $table): void {
            $table->index(['shop_id', 'supplier_id', 'doc_number'], 'shop_deliveries_shop_supplier_doc_ix');
            $table->index(['shop_id', 'ksef_ref'], 'shop_deliveries_shop_ksef_ref_ix');
        });
    }

    public function down(): void
    {
        Schema::table('shop_deliveries', function (Blueprint $table): void {
            $table->dropIndex('shop_deliveries_shop_ksef_ref_ix');
            $table->dropIndex('shop_deliveries_shop_supplier_doc_ix');
        });

        Schema::dropIfExists('shop_supplier_item_mappings');
    }
};
