<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('shops', 'slug')) {
            Schema::table('shops', function (Blueprint $table): void {
                $table->string('slug', 120)->nullable()->after('name');
            });
        }

        /** @var array<string, true> $used */
        $used = [];
        $shops = DB::table('shops')->orderBy('id')->get(['id', 'name', 'slug']);

        foreach ($shops as $shop) {
            $current = is_string($shop->slug) ? Str::lower(trim($shop->slug)) : '';
            $validCurrent = strlen($current) >= 2
                && strlen($current) <= 120
                && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $current) === 1
                && preg_match('/^\d+$/', $current) !== 1;

            if ($validCurrent && ! isset($used[$current])) {
                $used[$current] = true;
                if ($shop->slug !== $current) {
                    DB::table('shops')->where('id', $shop->id)->update(['slug' => $current]);
                }

                continue;
            }

            $base = trim(Str::limit(Str::slug((string) $shop->name), 108, ''), '-');
            if ($base === '') {
                $base = 'sklep';
            } elseif (ctype_digit($base)) {
                $base = 'sklep-'.$base;
            }

            $candidate = $base;
            $suffix = 2;
            while (isset($used[$candidate])) {
                $tail = '-'.$suffix;
                $prefix = trim(Str::limit($base, 120 - strlen($tail), ''), '-');
                $candidate = ($prefix !== '' ? $prefix : 'sklep').$tail;
                $suffix++;
            }

            $used[$candidate] = true;
            DB::table('shops')->where('id', $shop->id)->update(['slug' => $candidate]);
        }

        foreach (Schema::getColumns('shops') as $column) {
            if ($column['name'] === 'slug' && $column['nullable']) {
                Schema::table('shops', function (Blueprint $table): void {
                    $table->string('slug', 120)->nullable(false)->change();
                });

                break;
            }
        }

        if (! Schema::hasIndex('shops', ['slug'], 'unique')) {
            Schema::table('shops', function (Blueprint $table): void {
                $table->unique('slug');
            });
        }
    }

    public function down(): void
    {
        // Kolumna slug jest częścią pierwotnego schematu tabeli shops; brak destrukcyjnego cofania.
    }
};
