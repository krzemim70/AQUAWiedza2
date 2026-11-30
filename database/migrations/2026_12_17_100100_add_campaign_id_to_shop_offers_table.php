<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_offers', function (Blueprint $table): void {
            // Bez klucza obcego między modułami (Shops <-> Campaigns komunikują się przez kontrakty).
            $table->unsignedBigInteger('campaign_id')->nullable()->after('promo_to');
            $table->index('campaign_id');
        });
    }

    public function down(): void
    {
        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->dropIndex(['campaign_id']);
            $table->dropColumn('campaign_id');
        });
    }
};
