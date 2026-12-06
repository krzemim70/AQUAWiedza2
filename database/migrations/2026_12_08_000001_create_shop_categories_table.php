<?php

use App\Domain\Shops\ShopCategoryDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('shop_categories')->nullOnDelete();
            $table->string('slug', 120)->unique();
            $table->string('name', 120);
            $table->string('area', 32);
            $table->string('filter_column', 64)->nullable();
            $table->string('filter_value', 255)->nullable();
            $table->text('intro')->nullable();
            $table->text('description')->nullable();
            $table->string('seo_title', 65)->nullable();
            $table->string('seo_description', 320)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['parent_id', 'active', 'sort_order']);
            $table->index(['area', 'active']);
        });

        ShopCategoryDefaults::seed();
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_categories');
    }
};
