<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tank_supplies', function (Blueprint $table): void {
            if (! Schema::hasColumn('tank_supplies', 'opened_at')) {
                $table->timestamp('opened_at')->nullable()->after('balance_at');
            }
            if (! Schema::hasColumn('tank_supplies', 'manual_reminder_on')) {
                $table->date('manual_reminder_on')->nullable()->after('interval_days');
            }
            $table->decimal('dose_amount', 10, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('tank_supplies', function (Blueprint $table): void {
            if (Schema::hasColumn('tank_supplies', 'manual_reminder_on')) {
                $table->dropColumn('manual_reminder_on');
            }
            if (Schema::hasColumn('tank_supplies', 'opened_at')) {
                $table->dropColumn('opened_at');
            }
        });
    }
};
