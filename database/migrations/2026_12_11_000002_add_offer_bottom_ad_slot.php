<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        DB::table('ad_slots')->insertOrIgnore([
            [
                'code' => 'offer_bottom',
                'name' => 'Karta oferty: dół strony',
                'mode' => 'own_then_external',
                'external_html' => null,
                'external_provider' => null,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('ad_slots')->where('code', 'offer_bottom')->delete();
    }
};
