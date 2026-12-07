<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_reviews', function (Blueprint $table) {
            $table->foreignId('service_request_id')->nullable()->unique()->after('order_id')
                ->constrained('service_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shop_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_request_id');
        });
    }
};
