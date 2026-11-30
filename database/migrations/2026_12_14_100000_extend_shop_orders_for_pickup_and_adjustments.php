<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('state', 32)->default('new')->change();
            // Dotychczasowe zamówienia zachowują uzgodnioną płatność przed odbiorem.
            $table->string('payment_mode', 16)->default('online');
            $table->dateTime('decision_due_at', 6)->nullable();
            $table->dateTime('customer_due_at', 6)->nullable();
            $table->dateTime('payment_due_at', 6)->nullable();
            $table->dateTime('pickup_due_at', 6)->nullable();
            $table->string('adjustment_reason', 255)->nullable();
            $table->index(['state', 'decision_due_at', 'id']);
            $table->index(['state', 'customer_due_at', 'id']);
            $table->index(['state', 'pickup_due_at', 'id']);
        });
        Schema::table('shop_orders', fn (Blueprint $table) => $table->string('payment_mode', 16)->default('at_pickup')->change());

        Schema::table('shop_order_events', function (Blueprint $table) {
            $table->string('from_state', 32)->nullable()->change();
            $table->string('to_state', 32)->change();
        });

        Schema::table('shop_order_items', fn (Blueprint $table) => $table->unsignedInteger('qty_confirmed')->nullable());
        DB::table('shop_order_items')
            ->join('shop_reservations', 'shop_reservations.order_item_id', '=', 'shop_order_items.id')
            ->update(['shop_order_items.qty_confirmed' => DB::raw('shop_reservations.qty')]);
    }

    public function down(): void
    {
        Schema::table('shop_order_events', function (Blueprint $table) {
            $table->string('from_state', 16)->nullable()->change();
            $table->string('to_state', 16)->change();
        });
        Schema::table('shop_orders', function (Blueprint $table) {
            $table->string('state', 16)->default('new')->change();
            $table->dropIndex(['state', 'decision_due_at', 'id']);
            $table->dropIndex(['state', 'customer_due_at', 'id']);
            $table->dropIndex(['state', 'pickup_due_at', 'id']);
            $table->dropColumn(['payment_mode', 'decision_due_at', 'customer_due_at', 'payment_due_at', 'pickup_due_at', 'adjustment_reason']);
        });
        Schema::table('shop_order_items', fn (Blueprint $table) => $table->dropColumn('qty_confirmed'));
    }
};
