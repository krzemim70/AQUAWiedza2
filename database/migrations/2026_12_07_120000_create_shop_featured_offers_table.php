<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_featured_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained('shop_offers')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('placement', 24)->default('all');
            $table->string('source', 24)->default('admin');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->integer('priority')->default(0);
            $table->string('state', 24)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->timestamps();

            $table->index(['state', 'placement', 'starts_at', 'ends_at', 'priority'], 'shop_featured_offers_lookup_idx');
            $table->index(['shop_id', 'state'], 'shop_featured_offers_shop_state_idx');
            $table->index(['offer_id', 'state'], 'shop_featured_offers_offer_state_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_featured_offers');
    }
};
