<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tank_plans', function (Blueprint $table): void {
            $table->json('scene_layout')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tank_plans', function (Blueprint $table): void {
            $table->dropColumn('scene_layout');
        });
    }
};
