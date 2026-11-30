<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('catalog_photos', function (Blueprint $table): void {
            $table->unsignedBigInteger('shop_id')->nullable()->after('verified_at')->index();
            $table->string('shop_name')->nullable()->after('shop_id');
            $table->string('shop_status', 16)->nullable()->after('shop_name')->index();
            $table->text('shop_description')->nullable()->after('shop_status');
            $table->text('shop_declaration_text')->nullable()->after('shop_description');
            $table->timestamp('shop_declared_at')->nullable()->after('shop_declaration_text');
            $table->string('shop_terms_version', 16)->nullable()->after('shop_declared_at');
            $table->foreignId('submitted_by')->nullable()->after('shop_terms_version')->constrained('users')->nullOnDelete();
            $table->string('rejected_reason', 500)->nullable()->after('submitted_by');
            $table->timestamp('rejected_at')->nullable()->after('rejected_reason');
            $table->foreignId('rejected_by')->nullable()->after('rejected_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('catalog_photo_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('photo_id')->constrained('catalog_photos')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 32);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->index(['photo_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_photo_reports');

        Schema::table('catalog_photos', function (Blueprint $table): void {
            $table->dropForeign(['submitted_by']);
            $table->dropForeign(['rejected_by']);
            $table->dropIndex(['shop_id']);
            $table->dropIndex(['shop_status']);
            $table->dropColumn([
                'shop_id',
                'shop_name',
                'shop_status',
                'shop_description',
                'shop_declaration_text',
                'shop_declared_at',
                'shop_terms_version',
                'submitted_by',
                'rejected_reason',
                'rejected_at',
                'rejected_by',
            ]);
        });
    }
};
