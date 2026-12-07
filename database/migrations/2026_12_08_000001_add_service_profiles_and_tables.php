<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table): void {
            $table->string('profile_type', 24)->default('shop')->after('state');
            $table->index('profile_type');
        });

        Schema::table('shop_applications', function (Blueprint $table): void {
            $table->string('profile_type', 24)->default('shop')->after('phone');
            $table->index('profile_type');
        });

        Schema::table('shop_locations', function (Blueprint $table): void {
            $table->boolean('hide_street_address')->default(false)->after('address');
        });

        Schema::create('service_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('service_categories')->nullOnDelete();
            $table->string('slug', 120)->unique();
            $table->string('name', 120);
            $table->text('intro')->nullable();
            $table->text('description')->nullable();
            $table->string('seo_title', 160)->nullable();
            $table->string('seo_description', 320)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['active', 'parent_id', 'sort_order']);
        });

        $now = now();
        DB::table('service_categories')->insertOrIgnore([
            [
                'parent_id' => null,
                'slug' => 'zakladanie-akwarium',
                'name' => 'Zakładanie i aranżacja',
                'intro' => 'Projektowanie, montaż i uruchamianie zbiorników słodkowodnych oraz roślinnych.',
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
                'sort_order' => 10,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'parent_id' => null,
                'slug' => 'serwis-i-czyszczenie',
                'name' => 'Serwis i czyszczenie',
                'intro' => 'Regularna pielęgnacja, podmiany wody, czyszczenie filtrów i usuwanie glonów.',
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
                'sort_order' => 20,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'parent_id' => null,
                'slug' => 'szkolenia-i-konsultacje',
                'name' => 'Szkolenia i konsultacje',
                'intro' => 'Indywidualne doradztwo akwarystyczne, warsztaty i konsultacje techniczne.',
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
                'sort_order' => 30,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'parent_id' => null,
                'slug' => 'opieka-wakacyjna',
                'name' => 'Opieka wakacyjna',
                'intro' => 'Czasowa opieka nad akwarium podczas urlopu lub wyjazdu właściciela.',
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
                'sort_order' => 40,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'parent_id' => null,
                'slug' => 'przeprowadzka-akwarium',
                'name' => 'Przeprowadzka i relokacja',
                'intro' => 'Bezpieczny demontaż, transport zbiornika oraz obsady i ponowne uruchomienie.',
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
                'sort_order' => 50,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'parent_id' => null,
                'slug' => 'sprzet-i-pomiary',
                'name' => 'Montaż sprzętu i testy wody',
                'intro' => 'Instalacja filtracji, oświetlenia, zestawów CO2 oraz profesjonalne pomiary parametrów wody.',
                'description' => null,
                'seo_title' => null,
                'seo_description' => null,
                'sort_order' => 60,
                'active' => true,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        Schema::create('service_offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('shop_locations')->restrictOnDelete();
            $table->foreignId('category_id')->constrained('service_categories')->restrictOnDelete();
            $table->string('title', 160);
            $table->string('slug', 180);
            $table->text('description');
            $table->unsignedInteger('price_from_grosze');
            $table->unsignedInteger('price_to_grosze')->nullable();
            $table->string('price_unit', 20);
            $table->string('service_mode', 20);
            $table->unsignedSmallInteger('service_radius_km')->nullable();
            $table->unsignedInteger('travel_fee_grosze')->nullable();
            $table->string('lead_time_label', 80)->nullable();
            $table->string('state', 24)->default('draft');
            $table->string('moderation_reason', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['shop_id', 'state']);
            $table->index(['state', 'category_id']);
            $table->index(['location_id', 'state']);
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                'ALTER TABLE service_offers ADD CONSTRAINT chk_service_offers_price_range CHECK (price_to_grosze IS NULL OR price_to_grosze >= price_from_grosze)',
            );
        }

        Schema::create('service_offer_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('service_offer_id')->constrained('service_offers')->cascadeOnDelete();
            $table->string('path', 512);
            $table->string('alt_text', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('verification_state', 20)->default('pending');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['service_offer_id', 'sort_order']);
            $table->index('verification_state');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_offer_photos');
        Schema::dropIfExists('service_offers');
        Schema::dropIfExists('service_categories');

        Schema::table('shop_locations', function (Blueprint $table): void {
            $table->dropColumn('hide_street_address');
        });

        Schema::table('shop_applications', function (Blueprint $table): void {
            $table->dropIndex(['profile_type']);
            $table->dropColumn('profile_type');
        });

        Schema::table('shops', function (Blueprint $table): void {
            $table->dropIndex(['profile_type']);
            $table->dropColumn('profile_type');
        });
    }
};
