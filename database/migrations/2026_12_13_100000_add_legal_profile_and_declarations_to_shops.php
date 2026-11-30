<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use stdClass;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_applications', function (Blueprint $table) {
            $table->dateTime('prohibited_species_declared_at', 6)->nullable()->after('phone');
            $table->string('shop_terms_version', 16)->nullable()->after('prohibited_species_declared_at');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->string('address', 255)->nullable()->after('nip');
            $table->string('contact_email', 254)->nullable()->after('address');
            $table->string('contact_phone', 32)->nullable()->after('contact_email');
            $table->dateTime('prohibited_species_declared_at', 6)->nullable()->after('contact_phone');
            $table->string('shop_terms_version', 16)->nullable()->after('prohibited_species_declared_at');
            $table->dateTime('shop_terms_accepted_at', 6)->nullable()->after('shop_terms_version');
        });

        DB::table('shops')->orderBy('id')->get(['id', 'nip'])->each(function (stdClass $shop): void {
            $shopId = (int) $shop->id;
            $nip = (string) $shop->nip;

            $application = DB::table('shop_applications')
                ->where('nip', $nip)
                ->where('status', 'approved')
                ->orderByDesc('id')
                ->first(['address', 'phone']);

            $location = DB::table('shop_locations')
                ->where('shop_id', $shopId)
                ->orderBy('id')
                ->first(['address', 'phone']);

            $ownerEmail = DB::table('shop_members')
                ->join('users', 'users.id', '=', 'shop_members.user_id')
                ->where('shop_members.shop_id', $shopId)
                ->where('shop_members.role', 'owner')
                ->value('users.email');

            $address = self::nonEmpty($application?->address) ?? self::nonEmpty($location?->address);
            $phone = self::nonEmpty($application?->phone) ?? self::nonEmpty($location?->phone);
            $email = self::nonEmpty($ownerEmail);

            $updates = array_filter([
                'address' => $address,
                'contact_phone' => $phone,
                'contact_email' => $email,
            ], fn (?string $value): bool => $value !== null);

            if ($updates !== []) {
                DB::table('shops')->where('id', $shopId)->update($updates);
            }
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn([
                'address',
                'contact_email',
                'contact_phone',
                'prohibited_species_declared_at',
                'shop_terms_version',
                'shop_terms_accepted_at',
            ]);
        });

        Schema::table('shop_applications', function (Blueprint $table) {
            $table->dropColumn([
                'prohibited_species_declared_at',
                'shop_terms_version',
            ]);
        });
    }

    private static function nonEmpty(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
};
