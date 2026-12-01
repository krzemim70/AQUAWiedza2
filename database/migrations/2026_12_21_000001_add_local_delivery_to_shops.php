<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_locations', function (Blueprint $table) {
            $table->decimal('latitude', 9, 6)->nullable()->after('opening_hours');
            $table->decimal('longitude', 9, 6)->nullable()->after('latitude');
            $table->boolean('delivery_enabled')->default(false)->after('longitude');
            $table->unsignedSmallInteger('delivery_radius_km')->nullable()->after('delivery_enabled');
            $table->unsignedInteger('delivery_fee_grosze')->default(0)->after('delivery_radius_km');
            $table->unsignedInteger('delivery_free_from_grosze')->nullable()->after('delivery_fee_grosze');
        });

        Schema::create('shop_delivery_localities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('commune', 120)->nullable();
            $table->string('voivodeship', 60);
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->nullableTimestamps();

            $table->index('name');
            $table->unique(['name', 'commune', 'voivodeship'], 'shop_delivery_localities_name_commune_voivodeship_unique');
        });

        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('fulfilment_method', 16)->default('pickup')->after('fulfilment_mode');
            $table->unsignedInteger('delivery_fee_grosze')->default(0)->after('total_grosze');
        });

        Schema::table('shop_order_contacts', function (Blueprint $table) {
            $table->foreignId('delivery_locality_id')
                ->nullable()
                ->after('phone')
                ->constrained('shop_delivery_localities')
                ->nullOnDelete();
            $table->string('delivery_street', 255)->nullable()->after('delivery_locality_id');
            $table->string('delivery_postal_code', 16)->nullable()->after('delivery_street');
            $table->string('delivery_locality_name', 120)->nullable()->after('delivery_postal_code');
            $table->string('delivery_commune', 120)->nullable()->after('delivery_locality_name');
            $table->string('delivery_voivodeship', 60)->nullable()->after('delivery_commune');
            $table->decimal('delivery_distance_km', 6, 1)->nullable()->after('delivery_voivodeship');
        });
    }

    public function down(): void
    {
        Schema::table('shop_order_contacts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_locality_id');
            $table->dropColumn([
                'delivery_street',
                'delivery_postal_code',
                'delivery_locality_name',
                'delivery_commune',
                'delivery_voivodeship',
                'delivery_distance_km',
            ]);
        });

        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropColumn(['fulfilment_method', 'delivery_fee_grosze']);
        });

        Schema::dropIfExists('shop_delivery_localities');

        Schema::table('shop_locations', function (Blueprint $table) {
            $table->dropColumn([
                'latitude',
                'longitude',
                'delivery_enabled',
                'delivery_radius_km',
                'delivery_fee_grosze',
                'delivery_free_from_grosze',
            ]);
        });
    }
};
