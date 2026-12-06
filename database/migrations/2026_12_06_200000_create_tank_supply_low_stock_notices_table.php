<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tank_supply_low_stock_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supply_id')->constrained('tank_supplies')->cascadeOnDelete();
            $table->string('episode_key', 64);
            $table->timestamp('sent_at');

            $table->unique(['supply_id', 'episode_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tank_supply_low_stock_notices');
    }
};
