<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_order_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('author_role', 16);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('pseudonymized_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'id']);
            $table->index(['shop_id', 'author_role', 'read_at']);
            $table->index(['order_id', 'author_role', 'read_at']);
            $table->index(['author_id', 'created_at']);
        });

        Schema::create('shop_order_message_notices', function (Blueprint $table) {
            $table->foreignId('order_id')->constrained('shop_orders')->cascadeOnDelete();
            $table->string('recipient_side', 16);
            $table->dateTime('last_notified_at');

            $table->primary(['order_id', 'recipient_side']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_order_message_notices');
        Schema::dropIfExists('shop_order_messages');
    }
};
