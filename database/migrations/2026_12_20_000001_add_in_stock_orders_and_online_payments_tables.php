<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->boolean('allows_at_pickup')->default(true);
            $table->string('online_timing_override', 16)->nullable();
        });

        Schema::create('shop_merchant_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('external_merchant_id', 128);
            $table->string('external_pos_id', 128)->nullable();
            $table->string('kyc_status', 24)->default('pending');
            $table->string('payout_iban_masked', 16)->nullable();
            $table->dateTime('verified_at', 6)->nullable();
            $table->dateTime('last_synced_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'provider']);
            $table->unique(['provider', 'external_merchant_id']);
            $table->index(['shop_id', 'kyc_status']);
        });

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->string('fulfilment_mode', 16)->default('to_confirm')->after('payment_mode');
            $table->dateTime('paid_at', 6)->nullable()->after('decided_at');
            $table->unsignedInteger('paid_grosze')->default(0)->after('commission_grosze');
            $table->unsignedInteger('refunded_grosze')->default(0)->after('paid_grosze');
            $table->unsignedInteger('refunded_commission_grosze')->default(0)->after('refunded_grosze');
            $table->text('pickup_code_encrypted')->nullable()->after('note');
            $table->unsignedTinyInteger('pickup_code_attempts')->default(0)->after('pickup_code_encrypted');
            $table->boolean('cancelled_by_shop')->default(false)->after('pickup_code_attempts');
            $table->string('cancel_reason_code', 40)->nullable()->after('cancelled_by_shop');
            $table->dateTime('cancelled_at', 6)->nullable()->after('cancel_reason_code');

            $table->index(['shop_id', 'fulfilment_mode', 'paid_at'], 'shop_orders_in_stock_standing_idx');
            $table->index(['state', 'payment_due_at'], 'shop_orders_payment_due_idx');
        });

        Schema::table('shop_order_items', function (Blueprint $table): void {
            $table->unsignedInteger('refunded_qty')->default(0)->after('qty_confirmed');
        });

        Schema::create('shop_payment_intents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('checkout_id')->nullable()->constrained('shop_checkouts')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('provider', 32);
            $table->string('idempotency_key', 64)->unique();
            $table->string('provider_tx_id', 128)->nullable();
            $table->string('status', 24)->default('created');
            $table->unsignedInteger('amount_grosze');
            $table->char('currency', 3)->default('PLN');
            $table->string('redirect_url', 1024)->nullable();
            $table->dateTime('expires_at', 6);
            $table->dateTime('paid_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'provider_tx_id']);
            $table->index(['checkout_id', 'status']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('shop_payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_intent_id')->constrained('shop_payment_intents')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('external_merchant_id', 128);
            $table->unsignedInteger('gross_grosze');
            $table->unsignedInteger('commission_grosze')->default(0);
            $table->unsignedInteger('net_shop_grosze');
            $table->timestamps();

            $table->unique(['payment_intent_id', 'order_id']);
            $table->index(['order_id']);
            $table->index(['shop_id']);
        });

        Schema::create('shop_payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->foreignId('payment_intent_id')->constrained('shop_payment_intents')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('idempotency_key', 64)->unique();
            $table->string('provider_refund_id', 128)->nullable();
            $table->unsignedInteger('amount_grosze');
            $table->unsignedInteger('commission_refund_grosze')->default(0);
            $table->string('reason_code', 40);
            $table->string('note', 255)->nullable();
            $table->string('status', 24)->default('pending');
            $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('requested_at', 6);
            $table->dateTime('completed_at', 6)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index(['shop_id', 'requested_at']);
        });

        Schema::create('shop_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32);
            $table->string('event_id', 128);
            $table->string('provider_tx_id', 128)->nullable();
            $table->string('event_type', 64);
            $table->json('payload');
            $table->string('status', 24)->default('processed');
            $table->string('error_message', 255)->nullable();
            $table->dateTime('received_at', 6);
            $table->dateTime('processed_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['provider', 'event_id']);
            $table->index(['provider', 'provider_tx_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_webhook_events');
        Schema::dropIfExists('shop_payment_refunds');
        Schema::dropIfExists('shop_payment_allocations');
        Schema::dropIfExists('shop_payment_intents');

        Schema::table('shop_order_items', function (Blueprint $table): void {
            $table->dropColumn('refunded_qty');
        });

        Schema::table('shop_orders', function (Blueprint $table): void {
            $table->dropIndex('shop_orders_in_stock_standing_idx');
            $table->dropIndex('shop_orders_payment_due_idx');
            $table->dropColumn([
                'fulfilment_mode',
                'paid_at',
                'paid_grosze',
                'refunded_grosze',
                'refunded_commission_grosze',
                'pickup_code_encrypted',
                'pickup_code_attempts',
                'cancelled_by_shop',
                'cancel_reason_code',
                'cancelled_at',
            ]);
        });

        Schema::dropIfExists('shop_merchant_accounts');

        Schema::table('shops', function (Blueprint $table): void {
            $table->dropColumn(['allows_at_pickup', 'online_timing_override']);
        });
    }
};
