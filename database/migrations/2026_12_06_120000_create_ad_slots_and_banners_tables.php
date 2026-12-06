<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_slots', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name', 120);
            $table->string('mode', 32)->default('own_then_external');
            $table->text('external_html')->nullable();
            $table->string('external_provider', 120)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ad_banners', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('slot_id')->constrained('ad_slots')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('image_path', 512);
            $table->unsignedInteger('image_width');
            $table->unsignedInteger('image_height');
            $table->string('alt_text', 255);
            $table->string('target_url', 512);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->integer('priority')->default(0);
            $table->string('area_filter', 32)->nullable();
            $table->string('city_key', 120)->nullable();
            $table->boolean('active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['slot_id', 'active', 'starts_at', 'ends_at', 'priority'], 'ad_banners_resolve_idx');
        });

        $now = now();

        DB::table('ad_slots')->insertOrIgnore([
            [
                'code' => 'search_sidebar',
                'name' => 'Wyszukiwarka: kolumna boczna',
                'mode' => 'own_then_external',
                'external_html' => null,
                'external_provider' => null,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'promotions_sidebar',
                'name' => 'Promocje: kolumna boczna',
                'mode' => 'own_then_external',
                'external_html' => null,
                'external_provider' => null,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'home_mid',
                'name' => 'Strona główna: środek strony',
                'mode' => 'own_then_external',
                'external_html' => null,
                'external_provider' => null,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'product_bottom',
                'name' => 'Strona produktu: dół strony',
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
        Schema::dropIfExists('ad_banners');
        Schema::dropIfExists('ad_slots');
    }
};
