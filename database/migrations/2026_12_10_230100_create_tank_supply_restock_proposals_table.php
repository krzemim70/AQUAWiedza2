<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tank_supply_events', function (Blueprint $table): void {
            $table->string('source', 16)->default('manual')->change();
        });

        Schema::create('tank_supply_restock_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id')->unique();
            $table->unsignedBigInteger('offer_id');
            $table->unsignedBigInteger('shop_id');
            $table->string('shop_name', 160);
            $table->string('catalog_id', 64)->nullable();
            $table->string('product_name', 255);
            $table->string('variant', 120)->default('');
            $table->unsignedInteger('purchased_qty');
            $table->string('unit', 16)->nullable();
            $table->decimal('package_amount', 10, 2)->nullable();
            $table->foreignId('tank_id')->nullable()->constrained('tanks')->nullOnDelete();
            $table->foreignId('supply_id')->nullable()->constrained('tank_supplies')->nullOnDelete();
            $table->foreignId('supply_event_id')->nullable()->constrained('tank_supply_events')->nullOnDelete();
            $table->string('status', 20)->default('pending');
            $table->json('missing_fields')->nullable();
            $table->timestamp('purchased_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tank_supply_restock_proposals');
    }
};
