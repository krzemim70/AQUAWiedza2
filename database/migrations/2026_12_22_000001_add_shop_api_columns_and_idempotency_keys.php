<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->string('external_sku', 64)->nullable()->after('variant_key');
            $table->unique(['shop_id', 'location_id', 'external_sku'], 'shop_offers_shop_loc_ext_sku_uq');
        });

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->char('public_id', 30)->nullable()->after('id');
        });

        $orderIds = DB::table('shop_orders')
            ->whereNull('public_id')
            ->orderBy('id')
            ->pluck('id');

        foreach ($orderIds as $orderId) {
            DB::table('shop_orders')
                ->where('id', $orderId)
                ->update(['public_id' => 'ord_'.Str::ulid()->toBase32()]);
        }

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->char('public_id', 30)->nullable(false)->change();
            $table->unique('public_id', 'shop_orders_public_id_uq');
        });

        Schema::create('shop_api_idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('endpoint', 120);
            $table->string('idempotency_key', 64);
            $table->char('request_hash', 64);
            $table->string('state', 16)->default('processing');
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->json('response_body')->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('expires_at', 6);

            $table->unique(['shop_id', 'endpoint', 'idempotency_key'], 'shop_api_idem_shop_ep_key_uq');
            $table->index(['expires_at', 'id'], 'shop_api_idem_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_api_idempotency_keys');

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->dropUnique('shop_orders_public_id_uq');
            $table->dropColumn('public_id');
        });

        Schema::table('shop_offers', function (Blueprint $table): void {
            $table->dropUnique('shop_offers_shop_loc_ext_sku_uq');
            $table->dropColumn('external_sku');
        });
    }
};
