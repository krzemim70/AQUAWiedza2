<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('service_offer_id')->constrained('service_offers')->restrictOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('state', 24)->default('new');
            $table->string('service_title', 160);
            $table->unsignedInteger('price_from_grosze');
            $table->unsignedInteger('price_to_grosze')->nullable();
            $table->string('price_unit', 20);
            $table->string('service_mode', 20);
            $table->string('city', 120);
            $table->date('preferred_date')->nullable();
            $table->string('preferred_time_note', 120)->nullable();
            $table->unsignedInteger('tank_volume_l')->nullable();
            $table->text('description')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamp('consent_accepted_at')->nullable();
            $table->string('email_hash', 64)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('pseudonymize_at')->nullable();
            $table->timestamp('pseudonymized_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'state']);
            $table->index(['user_id', 'state']);
            $table->index(['service_offer_id', 'created_at']);
            $table->index(['pseudonymized_at', 'pseudonymize_at']);
            $table->index(['email_hash', 'created_at']);
        });

        Schema::create('service_request_contacts', function (Blueprint $table): void {
            $table->foreignId('request_id')->primary()->constrained('service_requests')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('email', 254)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('address', 255)->nullable();
        });

        Schema::create('service_request_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->unsignedInteger('request_version');
            $table->string('from_state', 24)->nullable();
            $table->string('to_state', 24);
            $table->string('reason', 500)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');

            $table->index(['request_id', 'id']);
        });

        Schema::create('service_request_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('author_role', 16);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('pseudonymized_at')->nullable();
            $table->timestamps();

            $table->index(['request_id', 'id']);
            $table->index(['shop_id', 'author_role', 'read_at']);
            $table->index(['author_id', 'created_at']);
        });

        Schema::create('service_request_message_notices', function (Blueprint $table): void {
            $table->foreignId('request_id')->constrained('service_requests')->cascadeOnDelete();
            $table->string('recipient_side', 16);
            $table->timestamp('last_notified_at');

            $table->primary(['request_id', 'recipient_side']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_request_message_notices');
        Schema::dropIfExists('service_request_messages');
        Schema::dropIfExists('service_request_events');
        Schema::dropIfExists('service_request_contacts');
        Schema::dropIfExists('service_requests');
    }
};
