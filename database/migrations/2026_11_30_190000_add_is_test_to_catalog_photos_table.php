<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_photos', function (Blueprint $table): void {
            $table->boolean('is_test')->default(false)->after('verified')->index();
        });
    }

    public function down(): void
    {
        Schema::table('catalog_photos', function (Blueprint $table): void {
            $table->dropIndex(['is_test']);
            $table->dropColumn('is_test');
        });
    }
};
