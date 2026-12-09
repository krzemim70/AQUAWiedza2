<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_offer_views', function (Blueprint $table): void {
            $table->foreignId('offer_id')->constrained('shop_offers')->cascadeOnDelete();
            $table->date('view_date');
            $table->unsignedInteger('views')->default(0);

            $table->primary(['offer_id', 'view_date']);
            $table->index(['view_date', 'offer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_offer_views');
    }
};
