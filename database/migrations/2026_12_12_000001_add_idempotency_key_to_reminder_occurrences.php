<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_occurrences', function (Blueprint $table): void {
            $table->string('idempotency_key', 64)->nullable()->after('completed_by');
            $table->unique(['reminder_id', 'idempotency_key'], 'reminder_occurrences_reminder_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('reminder_occurrences', function (Blueprint $table): void {
            $table->dropUnique('reminder_occurrences_reminder_idempotency_unique');
            $table->dropColumn('idempotency_key');
        });
    }
};
