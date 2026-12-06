<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_shipping_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('fee_grosze')->default(0);
            $table->unsignedInteger('free_from_grosze')->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['location_id', 'active', 'sort_order'], 'shop_shipping_methods_loc_active_sort_idx');
            $table->index(['shop_id', 'location_id'], 'shop_shipping_methods_shop_loc_idx');
        });

        Schema::table('shop_offers', function (Blueprint $table) {
            $table->boolean('shippable')->default(false);
        });

        DB::table('shop_offers')
            ->whereNotIn('area', ['fauna', 'flora'])
            ->update(['shippable' => true]);

        Schema::table('shop_orders', function (Blueprint $table) {
            $table->foreignId('shipping_method_id')
                ->nullable()
                ->constrained('shop_shipping_methods')
                ->nullOnDelete();
            $table->string('shipping_method_name', 120)->nullable();
            $table->unsignedInteger('shipping_fee_grosze')->default(0);
            $table->string('shipping_carrier', 120)->nullable();
            $table->string('tracking_number', 120)->nullable();
            $table->dateTime('shipped_at')->nullable();
        });

        Schema::table('shop_order_contacts', function (Blueprint $table) {
            $table->string('shipping_recipient_name', 120)->nullable();
            $table->string('shipping_street', 255)->nullable();
            $table->string('shipping_postal_code', 16)->nullable();
            $table->string('shipping_city', 120)->nullable();
            $table->string('shipping_phone', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_order_contacts', function (Blueprint $table) {
            $table->dropColumn([
                'shipping_recipient_name',
                'shipping_street',
                'shipping_postal_code',
                'shipping_city',
                'shipping_phone',
            ]);
        });

        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shipping_method_id');
            $table->dropColumn([
                'shipping_method_name',
                'shipping_fee_grosze',
                'shipping_carrier',
                'tracking_number',
                'shipped_at',
            ]);
        });

        Schema::table('shop_offers', function (Blueprint $table) {
            $table->dropColumn('shippable');
        });

        Schema::dropIfExists('shop_shipping_methods');
    }
};
