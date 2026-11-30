<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->areas(['fauna', 'flora', 'equipment', 'care', 'decorations']);

        Schema::create('asset_provenance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('catalog_records')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('path', 512);
            $table->double('scale_cm')->nullable();
            $table->string('licence');
            $table->boolean('attribution_required');
            $table->string('author');
            $table->string('source', 512);
            $table->boolean('verified');
            $table->char('revision', 64);
            $table->unique(['record_id', 'kind']);
        });
    }

    public function down(): void
    {
        if (DB::table('catalog_id_registry')->where('area', 'decorations')->exists()) {
            throw new RuntimeException('Cofnięcie migracji wymaga zachowania identyfikatorów dekoracji.');
        }
        $this->areas(['fauna', 'flora', 'equipment', 'care']);
        Schema::dropIfExists('asset_provenance');
    }

    /** @param list<string> $areas */
    private function areas(array $areas): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            foreach (['catalog_id_registry', 'catalog_records'] as $name) {
                Schema::table($name, fn (Blueprint $table) => $table->enum('area', $areas)->change());
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
