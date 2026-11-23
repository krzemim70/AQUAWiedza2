<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_terms_versions', function (Blueprint $table) {
            $table->id();
            $table->string('version', 16)->unique();
            $table->string('title', 255);
            $table->text('summary');
            $table->mediumText('body');
            $table->dateTime('effective_from', 6);
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('notified_at', 6)->nullable();
            $table->timestamps(6);

            $table->index(['effective_from', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_terms_versions');
    }
};
