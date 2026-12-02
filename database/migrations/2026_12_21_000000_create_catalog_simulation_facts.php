<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_simulation_facts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')->constrained('catalog_import_batches')->cascadeOnDelete();
            $table->foreignId('entry_id')->nullable()->constrained('catalog_entries')->cascadeOnDelete();
            $table->string('feature', 20);
            $table->string('period', 12);
            $table->json('details');
            $table->string('source_ref', 500);
            $table->text('evidence_quote');
            $table->string('status', 10)->default('draft');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->uuid('revision');
            $table->timestamps();

            $table->index(['batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_simulation_facts');
    }
};
