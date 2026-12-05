<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->string('ean', 13)->nullable()->after('external_sku');
            $table->index(['ean', 'state'], 'shop_offers_ean_state_idx');
        });
    }

    public function down(): void
    {
        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->dropIndex('shop_offers_ean_state_idx');
            $table->dropColumn('ean');
        });
    }
};
