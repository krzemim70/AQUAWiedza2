<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_city_alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('city_key', 120);
            $table->string('city_label', 120);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'city_key']);
            $table->index('city_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_city_alerts');
    }
};
