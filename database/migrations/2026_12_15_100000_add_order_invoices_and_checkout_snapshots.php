<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_checkouts', function (Blueprint $table) {
            $table->char('cart_hash', 64)->nullable();
        });

        Schema::table('shop_orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('commission_bps')->default(0);
            $table->unsignedBigInteger('commission_grosze')->default(0);
            $table->string('customer_terms_version', 16)->nullable();
            $table->string('shop_terms_version', 16)->nullable();
            $table->string('withdrawal_notice_version', 16)->nullable();
            $table->json('seller_snapshot')->nullable();
        });

        Schema::create('shop_order_invoices', function (Blueprint $table) {
            $table->foreignId('order_id')->primary()->constrained('shop_orders')->cascadeOnDelete();
            $table->char('buyer_nip', 10);
            $table->string('company_name', 255);
            $table->string('address', 255);
            $table->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_invoices');

        Schema::table('shop_orders', function (Blueprint $table) {
            $table->dropColumn([
                'commission_bps',
                'commission_grosze',
                'customer_terms_version',
                'shop_terms_version',
                'withdrawal_notice_version',
                'seller_snapshot',
            ]);
        });

        Schema::table('shop_checkouts', function (Blueprint $table) {
            $table->dropColumn('cart_hash');
        });
    }
};
