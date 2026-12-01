<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_stock_movements', function (Blueprint $table): void {
            $table->string('kind', 32)->change();
        });
    }

    public function down(): void
    {
        // Bezpieczne poszerzenie kolumny: nie zawężamy istniejących wpisów ruchów magazynowych.
    }
};
