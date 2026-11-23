<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seo_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('path', 255)->unique();
            $table->string('kind', 16);
            $table->string('area', 16)->nullable();
            $table->string('legacy_id', 64)->nullable();
            $table->string('title', 160);
            $table->string('description', 320);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['kind', 'area', 'legacy_id']);
        });

        Schema::create('seo_entry_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seo_entry_id')->constrained('seo_entries')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->string('title', 160);
            $table->string('description', 320);
            $table->string('reason', 255);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');

            $table->unique(['seo_entry_id', 'version']);
        });

        Schema::create('seo_redirects', function (Blueprint $table): void {
            $table->id();
            $table->string('source_path', 255)->unique();
            $table->string('target_path', 255);
            $table->boolean('active')->default(true);
            $table->string('reason', 255)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['active', 'source_path']);
        });

        $now = now();
        $initialRedirects = [
            '/wp-login.php' => '/logowanie',
            '/dashboard' => '/moje-akwarium',
            '/redfield' => '/moje-akwarium/redfield',
            '/regulamin-platformy-aikwarium' => '/regulamin',
            '/polityka-prywatnosci' => '/prywatnosc',
            '/polityka-plikow-cookies-eu' => '/prywatnosc',
        ];

        $rows = [];
        foreach ($initialRedirects as $source => $target) {
            $rows[] = [
                'source_path' => $source,
                'target_path' => $target,
                'active' => true,
                'reason' => 'Migracja ze starej konfiguracji',
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('seo_redirects')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('seo_redirects');
        Schema::dropIfExists('seo_entry_versions');
        Schema::dropIfExists('seo_entries');
    }
};
