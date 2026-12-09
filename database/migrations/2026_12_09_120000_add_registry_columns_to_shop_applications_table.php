<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_applications', function (Blueprint $table): void {
            $table->string('registry_status')->nullable();
            $table->json('registry_data')->nullable();
            $table->timestamp('registry_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_applications', function (Blueprint $table): void {
            $table->dropColumn(['registry_status', 'registry_data', 'registry_checked_at']);
        });
    }
};
