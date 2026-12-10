<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('shop_locations', 'postal_code')) {
            Schema::table('shop_locations', function (Blueprint $table): void {
                $table->string('postal_code', 10)->nullable()->after('address');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('shop_locations', 'postal_code')) {
            Schema::table('shop_locations', function (Blueprint $table): void {
                $table->dropColumn('postal_code');
            });
        }
    }
};
