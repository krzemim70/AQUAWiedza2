<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\AcceptConsents;
use App\Domain\IdentityAccess\Actions\ActivateAccount;
use App\Domain\IdentityAccess\Models\AccountType;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Settings\SettingVersion;
use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\Contracts\ShopTerms;
use App\Domain\Shops\Data\DeliveryData;
use App\Domain\Shops\Data\DeliveryLineData;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\Payments\MerchantOnboardingData;
use App\Domain\Shops\Data\SeedTestShopResult;
use App\Domain\Shops\Data\StockItemData;
use App\Domain\Shops\Data\SupplierData;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\Models\DeliverySource;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MerchantAccount;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Models\StockItem;
use App\Domain\Shops\Models\StockSource;
use App\Domain\Shops\Models\StockUnit;
use App\Domain\Shops\Models\Supplier;
use App\Domain\Shops\Models\VatRate;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Zakłada i aktualizuje idempotentnie sklep testowy („Akwarium Testowe”) wraz z kontami,
 * placówkami, miejscowościami dowozu, kartoteką magazynową, przyjęciem PZ oraz ofertami z katalogu.
 * Działa wyłącznie lokalnie oraz w testach automatycznych.
 */
class SeedTestShop
{
    public const OWNER_EMAIL = 'sklep.testowy@aikwarium.test';

    public const CUSTOMER_EMAIL = 'klient.testowy@aikwarium.test';

    public const SHOP_NAME = 'Akwarium Testowe';

    public const SHOP_NIP = '1234563218';

    public const SHOP_SLUG = 'akwarium-testowe-1234563218';

    public const LOCATION_WARSAW_NAME = 'Warszawa, odbiór osobisty';

    public const LOCATION_KRAKOW_NAME = 'Kraków, odbiór i dowóz';

    /** @var list<array{name: string, commune: string, voivodeship: string, latitude: float, longitude: float}> */
    private const DELIVERY_LOCALITIES = [
        // Kraków i miejscowości w promieniu 50 km
        ['name' => 'Kraków', 'commune' => 'Kraków', 'voivodeship' => 'małopolskie', 'latitude' => 50.0647, 'longitude' => 19.9450],
        ['name' => 'Wieliczka', 'commune' => 'Wieliczka', 'voivodeship' => 'małopolskie', 'latitude' => 49.9871, 'longitude' => 20.0648],
        ['name' => 'Niepołomice', 'commune' => 'Niepołomice', 'voivodeship' => 'małopolskie', 'latitude' => 50.0339, 'longitude' => 20.2175],
        ['name' => 'Skawina', 'commune' => 'Skawina', 'voivodeship' => 'małopolskie', 'latitude' => 49.9750, 'longitude' => 19.8283],
        ['name' => 'Myślenice', 'commune' => 'Myślenice', 'voivodeship' => 'małopolskie', 'latitude' => 49.8331, 'longitude' => 19.9408],
        ['name' => 'Zabierzów', 'commune' => 'Zabierzów', 'voivodeship' => 'małopolskie', 'latitude' => 50.1156, 'longitude' => 19.7964],
        ['name' => 'Bochnia', 'commune' => 'Bochnia', 'voivodeship' => 'małopolskie', 'latitude' => 49.9692, 'longitude' => 20.4303],
        ['name' => 'Olkusz', 'commune' => 'Olkusz', 'voivodeship' => 'małopolskie', 'latitude' => 50.2811, 'longitude' => 19.5597],
        ['name' => 'Wadowice', 'commune' => 'Wadowice', 'voivodeship' => 'małopolskie', 'latitude' => 49.8836, 'longitude' => 19.4936],
        ['name' => 'Krzeszowice', 'commune' => 'Krzeszowice', 'voivodeship' => 'małopolskie', 'latitude' => 50.1419, 'longitude' => 19.6319],
        ['name' => 'Proszowice', 'commune' => 'Proszowice', 'voivodeship' => 'małopolskie', 'latitude' => 50.1931, 'longitude' => 20.2886],
        ['name' => 'Słomniki', 'commune' => 'Słomniki', 'voivodeship' => 'małopolskie', 'latitude' => 50.2414, 'longitude' => 20.0819],
        ['name' => 'Dobczyce', 'commune' => 'Dobczyce', 'voivodeship' => 'małopolskie', 'latitude' => 49.8789, 'longitude' => 20.0889],
        ['name' => 'Kalwaria Zebrzydowska', 'commune' => 'Kalwaria Zebrzydowska', 'voivodeship' => 'małopolskie', 'latitude' => 49.8692, 'longitude' => 19.6772],
        ['name' => 'Chrzanów', 'commune' => 'Chrzanów', 'voivodeship' => 'małopolskie', 'latitude' => 50.1356, 'longitude' => 19.4022],
        ['name' => 'Trzebinia', 'commune' => 'Trzebinia', 'voivodeship' => 'małopolskie', 'latitude' => 50.1597, 'longitude' => 19.4706],
        ['name' => 'Miechów', 'commune' => 'Miechów', 'voivodeship' => 'małopolskie', 'latitude' => 50.3578, 'longitude' => 20.0325],
        ['name' => 'Zielonki', 'commune' => 'Zielonki', 'voivodeship' => 'małopolskie', 'latitude' => 50.1186, 'longitude' => 19.9350],
        ['name' => 'Michałowice', 'commune' => 'Michałowice', 'voivodeship' => 'małopolskie', 'latitude' => 50.1683, 'longitude' => 19.9978],
        ['name' => 'Mogilany', 'commune' => 'Mogilany', 'voivodeship' => 'małopolskie', 'latitude' => 49.9394, 'longitude' => 19.8906],
        ['name' => 'Świątniki Górne', 'commune' => 'Świątniki Górne', 'voivodeship' => 'małopolskie', 'latitude' => 49.9347, 'longitude' => 19.9547],
        ['name' => 'Liszki', 'commune' => 'Liszki', 'voivodeship' => 'małopolskie', 'latitude' => 50.0369, 'longitude' => 19.7664],
        ['name' => 'Czernichów', 'commune' => 'Czernichów', 'voivodeship' => 'małopolskie', 'latitude' => 49.9889, 'longitude' => 19.6797],
        ['name' => 'Alwernia', 'commune' => 'Alwernia', 'voivodeship' => 'małopolskie', 'latitude' => 50.0628, 'longitude' => 19.5425],
        ['name' => 'Zator', 'commune' => 'Zator', 'voivodeship' => 'małopolskie', 'latitude' => 49.9964, 'longitude' => 19.4378],
        ['name' => 'Brzesko', 'commune' => 'Brzesko', 'voivodeship' => 'małopolskie', 'latitude' => 49.9692, 'longitude' => 20.6064],
        ['name' => 'Gdów', 'commune' => 'Gdów', 'voivodeship' => 'małopolskie', 'latitude' => 49.9089, 'longitude' => 20.1972],
        // Miejscowości poza promieniem 50 km od Krakowa (do testu odmowy dowozu)
        ['name' => 'Tarnów', 'commune' => 'Tarnów', 'voivodeship' => 'małopolskie', 'latitude' => 50.0121, 'longitude' => 20.9858],
        ['name' => 'Katowice', 'commune' => 'Katowice', 'voivodeship' => 'śląskie', 'latitude' => 50.2649, 'longitude' => 19.0238],
        ['name' => 'Nowy Sącz', 'commune' => 'Nowy Sącz', 'voivodeship' => 'małopolskie', 'latitude' => 49.6218, 'longitude' => 20.6970],
        ['name' => 'Kielce', 'commune' => 'Kielce', 'voivodeship' => 'świętokrzyskie', 'latitude' => 50.8661, 'longitude' => 20.6286],
        ['name' => 'Zakopane', 'commune' => 'Zakopane', 'voivodeship' => 'małopolskie', 'latitude' => 49.2992, 'longitude' => 19.9496],
        ['name' => 'Bielsko-Biała', 'commune' => 'Bielsko-Biała', 'voivodeship' => 'śląskie', 'latitude' => 49.8224, 'longitude' => 19.0449],
        // Warszawa i miejscowości podwarszawskie
        ['name' => 'Warszawa', 'commune' => 'Warszawa', 'voivodeship' => 'mazowieckie', 'latitude' => 52.2297, 'longitude' => 21.0122],
        ['name' => 'Piaseczno', 'commune' => 'Piaseczno', 'voivodeship' => 'mazowieckie', 'latitude' => 52.0736, 'longitude' => 21.0269],
        ['name' => 'Pruszków', 'commune' => 'Pruszków', 'voivodeship' => 'mazowieckie', 'latitude' => 52.1700, 'longitude' => 20.8122],
        ['name' => 'Legionowo', 'commune' => 'Legionowo', 'voivodeship' => 'mazowieckie', 'latitude' => 52.4022, 'longitude' => 20.9278],
        ['name' => 'Marki', 'commune' => 'Marki', 'voivodeship' => 'mazowieckie', 'latitude' => 52.3264, 'longitude' => 21.1061],
        ['name' => 'Ząbki', 'commune' => 'Ząbki', 'voivodeship' => 'mazowieckie', 'latitude' => 52.2931, 'longitude' => 21.1164],
        ['name' => 'Otwock', 'commune' => 'Otwock', 'voivodeship' => 'mazowieckie', 'latitude' => 52.1058, 'longitude' => 21.2611],
        ['name' => 'Łomianki', 'commune' => 'Łomianki', 'voivodeship' => 'mazowieckie', 'latitude' => 52.3392, 'longitude' => 20.8886],
    ];

    public function __construct(
        private ActivateAccount $activateAccount,
        private AcceptConsents $acceptConsents,
        private OpenShop $openShop,
        private AcceptShopDpa $acceptShopDpa,
        private AddMember $addMember,
        private SaveLocation $saveLocation,
        private SaveSupplier $saveSupplier,
        private SaveOffer $saveOffer,
        private PublishOffer $publishOffer,
        private SetAvailableQuantity $setAvailableQuantity,
        private SaveStockItem $saveStockItem,
        private ReceiveDelivery $receiveDelivery,
        private Catalog $catalog,
        private Settings $settings,
        private ShopTerms $shopTerms,
        private PaymentGateway $gateway,
        private FakePaymentGateway $fakeGateway,
    ) {}

    public function handle(): SeedTestShopResult
    {
        if (! app()->isLocal() && ! app()->runningUnitTests()) {
            throw new RuntimeException('Polecenie zakładania sklepu testowego działa wyłącznie w środowisku lokalnym lub w testach.');
        }

        $password = $this->resolvePassword();

        $owner = $this->upsertAccount(
            email: self::OWNER_EMAIL,
            name: 'Właściciel Sklepu Testowego',
            password: $password,
            type: AccountType::Shop,
            city: 'Kraków',
        );

        $customer = $this->upsertAccount(
            email: self::CUSTOMER_EMAIL,
            name: 'Klient Testowy',
            password: $password,
            type: AccountType::Aquarist,
            city: 'Kraków',
        );

        $shop = $this->upsertShop($owner);
        $adminEmail = $this->attachLocalAdmin($owner, $shop);
        $this->onboardFakeMerchant($shop);

        $warsaw = $this->upsertLocation(
            owner: $owner,
            shop: $shop,
            data: new LocationData(
                name: self::LOCATION_WARSAW_NAME,
                address: 'ul. Testowa 1, 00-001 Warszawa',
                city: 'Warszawa',
                phone: '+48 220 000 001',
                openingHours: 'Pn-Pt 10:00-18:00, Sb 10:00-14:00',
                active: true,
                latitude: 52.2297,
                longitude: 21.0122,
                postalCode: '00-001',
            ),
            deliveryAttributes: [
                'latitude' => 52.2297,
                'longitude' => 21.0122,
                'delivery_enabled' => false,
                'delivery_radius_km' => 0,
                'delivery_fee_grosze' => 0,
                'delivery_free_from_grosze' => null,
            ],
        );

        $krakow = $this->upsertLocation(
            owner: $owner,
            shop: $shop,
            data: new LocationData(
                name: self::LOCATION_KRAKOW_NAME,
                address: 'ul. Testowa 10, 31-001 Kraków',
                city: 'Kraków',
                phone: '+48 120 000 002',
                openingHours: 'Pn-Pt 10:00-19:00, Sb 10:00-15:00',
                active: true,
                latitude: 50.0647,
                longitude: 19.9450,
                deliveryEnabled: true,
                deliveryRadiusKm: 50,
                deliveryFeeGrosze: 1999,
                deliveryFreeFromGrosze: 30000,
                postalCode: '31-001',
            ),
            deliveryAttributes: [
                'latitude' => 50.0647,
                'longitude' => 19.9450,
                'delivery_enabled' => true,
                'delivery_radius_km' => 50,
                'delivery_fee_grosze' => 1999,
                'delivery_free_from_grosze' => 30000,
            ],
        );

        $localitiesCount = $this->seedDeliveryLocalities();

        $supplier = $this->upsertSupplier($owner, $shop);
        $pool = $this->collectCatalogPool();
        $hasActiveCatalog = $pool !== [];

        if ($hasActiveCatalog) {
            [$warsawEntries, $krakowEntries] = $this->splitEntriesForLocations($pool);
            $this->ensureOfferLimitAllows(count($warsawEntries) + count($krakowEntries), $owner->id);

            $this->seedLocationInventory($owner, $shop, $warsaw, 'WAW', $supplier, $warsawEntries);
            $this->seedLocationInventory($owner, $shop, $krakow, 'KRK', $supplier, $krakowEntries);
        }

        $shop->refresh();
        if ($shop->state !== ShopState::Active) {
            $shop->forceFill([
                'state' => ShopState::Active,
                'activated_at' => $shop->activated_at ?? now(),
            ])->save();
        }

        $inStockOffersCount = Offer::where('shop_id', $shop->id)
            ->where('stock_source', StockSource::Backoffice->value)
            ->whereNotNull('stock_item_id')
            ->count();

        $inStockAvailableOffersCount = Offer::where('shop_id', $shop->id)
            ->where('stock_source', StockSource::Backoffice->value)
            ->whereNotNull('stock_item_id')
            ->where('free_qty', '>', 0)
            ->count();

        $toConfirmOffersCount = Offer::where('shop_id', $shop->id)
            ->where('stock_source', StockSource::Manual->value)
            ->count();

        return new SeedTestShopResult(
            shopId: $shop->id,
            shopName: $shop->name,
            shopSlug: $shop->slug,
            ownerEmail: $owner->email,
            customerEmail: $customer->email,
            adminEmail: $adminEmail,
            locationsCount: Location::where('shop_id', $shop->id)->count(),
            inStockOffersCount: $inStockOffersCount,
            inStockAvailableOffersCount: $inStockAvailableOffersCount,
            toConfirmOffersCount: $toConfirmOffersCount,
            localitiesCount: $localitiesCount,
            hasActiveCatalog: $hasActiveCatalog,
        );
    }

    private function resolvePassword(): string
    {
        $password = config('app.dev_test_password');
        if (! is_string($password) || $password === '') {
            $password = config('app.dev_admin_password');
        }

        if (! is_string($password) || $password === '') {
            throw ValidationException::withMessages([
                'password' => 'Brak skonfigurowanego hasła testowego. Ustaw DEV_TEST_PASSWORD lub DEV_ADMIN_PASSWORD w pliku .env.',
            ]);
        }

        return $password;
    }

    private function upsertAccount(
        string $email,
        string $name,
        string $password,
        AccountType $type,
        ?string $city = null,
    ): User {
        $user = User::where('email', $email)->first();

        if ($user === null) {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'type' => $type,
                'city' => $city,
            ]);
        } else {
            $user->forceFill([
                'name' => $name,
                'password' => $password,
                'type' => $type,
                'city' => $city ?? $user->city,
                'suspended_at' => null,
            ])->save();
        }

        $this->activateAccount->handle($user);

        if (! $this->acceptConsents->current($user)) {
            $this->acceptConsents->handle($user, false, null);
        }

        return $user->refresh();
    }

    private function upsertShop(User $owner): Shop
    {
        $termsVersion = $this->shopTerms->currentVersion() ?? '1.0';
        $address = 'ul. Testowa 10, 31-001 Kraków (sklep testowy)';
        $phone = '+48 120 000 000';

        $shop = Shop::where('slug', self::SHOP_SLUG)
            ->orWhere('nip', self::SHOP_NIP)
            ->first();

        if ($shop === null) {
            $shop = $this->openShop->handle(
                owner: $owner,
                name: self::SHOP_NAME,
                nip: self::SHOP_NIP,
                address: $address,
                contactPhone: $phone,
                contactEmail: self::OWNER_EMAIL,
                prohibitedSpeciesDeclaredAt: now(),
                shopTermsVersion: $termsVersion,
            );
        } else {
            $shop->forceFill([
                'name' => self::SHOP_NAME,
                'slug' => self::SHOP_SLUG,
                'address' => $address,
                'contact_email' => self::OWNER_EMAIL,
                'contact_phone' => $phone,
                'prohibited_species_declared_at' => $shop->prohibited_species_declared_at ?? now(),
                'shop_terms_version' => $termsVersion,
                'shop_terms_accepted_at' => $shop->shop_terms_accepted_at ?? now(),
            ])->save();
        }

        $shop->forceFill([
            'slug' => self::SHOP_SLUG,
            'billing_plan' => 'backoffice',
            'plan_ends_at' => now()->addYears(2),
            'in_stock_suspended_at' => null,
            'in_stock_suspension_reason' => null,
            'allows_at_pickup' => true,
        ])->save();

        $this->acceptShopDpa->handle($owner, $shop);

        return $shop->refresh();
    }

    private function attachLocalAdmin(User $owner, Shop $shop): ?string
    {
        $adminEmail = config('app.dev_admin_email');
        if (! is_string($adminEmail) || trim($adminEmail) === '') {
            return null;
        }

        $admin = User::where('email', trim($adminEmail))->first();
        if ($admin === null || $admin->isSuspended()) {
            return null;
        }

        if (! Member::where('shop_id', $shop->id)->where('user_id', $admin->id)->exists()) {
            $this->addMember->handle($owner, $shop, $admin->email);
        }

        return $admin->email;
    }

    private function onboardFakeMerchant(Shop $shop): void
    {
        $gateway = $this->gateway->providerKey() === 'fake' ? $this->gateway : $this->fakeGateway;
        $status = $gateway->registerOrSyncMerchant(new MerchantOnboardingData(
            shopId: $shop->id,
            name: $shop->name,
            nip: $shop->nip,
            address: $shop->address,
            email: $shop->contact_email,
            phone: $shop->contact_phone,
            ibanMasked: 'PL**...0001',
        ));

        $now = now();
        MerchantAccount::updateOrCreate(
            ['shop_id' => $shop->id, 'provider' => $gateway->providerKey()],
            [
                'external_merchant_id' => $status->externalMerchantId,
                'external_pos_id' => $status->externalPosId,
                'kyc_status' => $status->kycStatus,
                'payout_iban_masked' => $status->payoutIbanMasked,
                'verified_at' => $status->kycStatus === MerchantAccount::STATUS_VERIFIED ? $now : null,
                'last_synced_at' => $now,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $deliveryAttributes
     */
    private function upsertLocation(User $owner, Shop $shop, LocationData $data, array $deliveryAttributes): Location
    {
        $existing = Location::where('shop_id', $shop->id)->where('name', $data->name)->first();
        $location = $this->saveLocation->handle($owner, $shop, $data, $existing);

        if (Schema::hasColumns('shop_locations', [
            'latitude',
            'longitude',
            'delivery_enabled',
            'delivery_radius_km',
            'delivery_fee_grosze',
            'delivery_free_from_grosze',
        ])) {
            $location->forceFill($deliveryAttributes)->save();
        }

        return $location->refresh();
    }

    private function seedDeliveryLocalities(): int
    {
        $localityClass = $this->resolveModelClass('App\\Domain\\Shops\\Models\\DeliveryLocality');

        if ($localityClass === null || ! Schema::hasTable('shop_delivery_localities')) {
            return 0;
        }

        foreach (self::DELIVERY_LOCALITIES as $row) {
            $locality = $localityClass::query()->firstOrNew(['name' => $row['name']]);
            $locality->forceFill($row)->save();
        }

        return $localityClass::query()->count();
    }

    /** @return class-string<Model>|null */
    private function resolveModelClass(string $className): ?string
    {
        if (! class_exists($className) || ! is_subclass_of($className, Model::class)) {
            return null;
        }

        return $className;
    }

    private function upsertSupplier(User $owner, Shop $shop): Supplier
    {
        $existing = Supplier::where('shop_id', $shop->id)
            ->where('name', 'Hurtownia Testowa AquaHurt')
            ->first();

        return $this->saveSupplier->handle(
            actor: $owner,
            shop: $shop,
            data: new SupplierData(
                name: 'Hurtownia Testowa AquaHurt',
                nip: '7740001454',
                email: 'hurtownia.testowa@aikwarium.test',
                phone: '+48 120 000 099',
                defaultPaymentDays: 14,
                active: true,
            ),
            supplier: $existing,
        );
    }

    /**
     * Zbiera z aktywnej partii katalogu zbalansowaną pulę ze wszystkich obszarów
     * (ryby, bezkręgowce, rośliny, wyposażenie, pielęgnacja, dekoracje DK).
     *
     * @return list<CatalogEntry>
     */
    private function collectCatalogPool(): array
    {
        if ($this->catalog->activeBatchId() === null) {
            return [];
        }

        $fauna = $this->catalog->snapshot(Area::Fauna);
        $invertebrates = [];
        $fish = [];
        foreach ($fauna as $entry) {
            $type = mb_strtolower(trim($entry->fields['Typ'] ?? 'Ryba'));
            if ($type !== '' && $type !== 'ryba') {
                $invertebrates[] = $entry;
            } else {
                $fish[] = $entry;
            }
        }

        /** @var list<list<CatalogEntry>> $buckets */
        $buckets = array_values(array_filter([
            $invertebrates,
            $fish,
            $this->catalog->snapshot(Area::Flora),
            $this->catalog->snapshot(Area::Equipment),
            $this->catalog->snapshot(Area::Care),
            $this->catalog->snapshot(Area::Decorations),
        ], static fn (array $bucket): bool => $bucket !== []));

        if ($buckets === []) {
            return [];
        }

        $merged = [];
        $seen = [];
        $maxLen = max(array_map('count', $buckets));

        for ($i = 0; $i < $maxLen; $i++) {
            foreach ($buckets as $bucket) {
                if (! isset($bucket[$i])) {
                    continue;
                }
                $entry = $bucket[$i];
                $key = $entry->area->value.':'.$entry->id;
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $merged[] = $entry;
                }
            }
        }

        return $merged;
    }

    /**
     * Dzieli pulę katalogu pomiędzy dwie placówki: przy małym katalogu (<= 150 pozycji)
     * obie dostają wszystkie pozycje; przy większym każda ma >= 150 pozycji z częścią wspólną i wyłączną.
     *
     * @param  list<CatalogEntry>  $pool
     * @return array{0: list<CatalogEntry>, 1: list<CatalogEntry>}
     */
    private function splitEntriesForLocations(array $pool): array
    {
        $total = count($pool);
        if ($total <= 150) {
            return [$pool, $pool];
        }

        $poolSize = min($total, 220);
        $slice = array_slice($pool, 0, $poolSize);
        $exclusiveEach = min(40, (int) floor(($poolSize - 150) / 2));

        $warsawOnly = [];
        $krakowOnly = [];
        $shared = [];

        foreach ($slice as $index => $entry) {
            if ($index % 5 === 0 && count($warsawOnly) < $exclusiveEach) {
                $warsawOnly[] = $entry;
            } elseif ($index % 5 === 1 && count($krakowOnly) < $exclusiveEach) {
                $krakowOnly[] = $entry;
            } else {
                $shared[] = $entry;
            }
        }

        return [
            [...$shared, ...$warsawOnly],
            [...$shared, ...$krakowOnly],
        ];
    }

    private function ensureOfferLimitAllows(int $requiredOffers, int $actorId): void
    {
        /** @var array<string, mixed> $activation */
        $activation = $this->settings->get(SettingKey::ShopActivation);
        $neededLimit = max(2000, $requiredOffers + 100);
        if ((int) ($activation['offer_limit'] ?? 150) >= $neededLimit) {
            return;
        }

        $effectiveFrom = now()->subSecond();
        while (SettingVersion::where('key', SettingKey::ShopActivation->value)->where('effective_from', $effectiveFrom)->exists()) {
            $effectiveFrom = $effectiveFrom->copy()->addSecond();
        }

        SettingVersion::create([
            'key' => SettingKey::ShopActivation->value,
            'value' => [
                'threshold' => (int) ($activation['threshold'] ?? 50),
                'offer_limit' => $neededLimit,
            ],
            'effective_from' => $effectiveFrom,
            'created_by' => $actorId,
            'reason' => 'Limit ofert pod sklep testowy (shops:seed-test)',
        ]);
        $this->settings->forget(SettingKey::ShopActivation);
    }

    /**
     * @param  list<CatalogEntry>  $entries
     */
    private function seedLocationInventory(
        User $owner,
        Shop $shop,
        Location $location,
        string $locationCode,
        Supplier $supplier,
        array $entries,
    ): void {
        /** @var array<string, mixed> $bounds */
        $bounds = $this->settings->get(SettingKey::ShopOfferBounds);
        $minPrice = max(1, (int) $this->settings->get(SettingKey::ShopMinPrice));
        $maxPrice = (int) ($bounds['max_price_grosze'] ?? 10000000);
        $maxQty = max(1, (int) ($bounds['max_qty'] ?? 1000));

        $inStockEntries = [];
        $toConfirmEntries = [];

        foreach ($entries as $index => $entry) {
            if ($index % 5 < 3) {
                $inStockEntries[] = $entry;
            } else {
                $toConfirmEntries[] = $entry;
            }
        }

        $inStockCount = count($inStockEntries);
        $zeroCount = match (true) {
            $inStockCount >= 10 => 3,
            $inStockCount >= 4 => 1,
            default => 0,
        };
        $zeroStartIndex = $inStockCount - $zeroCount;

        $shortExpiryIndices = [];
        $shortExpiryTarget = min($zeroStartIndex, $inStockCount >= 10 ? 3 : 1);
        $step = $zeroStartIndex > $shortExpiryTarget * 2 ? 3 : 1;
        for ($i = 0; $i < $zeroStartIndex && count($shortExpiryIndices) < $shortExpiryTarget; $i += $step) {
            $shortExpiryIndices[$i] = true;
        }

        /** @var list<DeliveryLineData> $deliveryLines */
        $deliveryLines = [];

        foreach ($inStockEntries as $idx => $entry) {
            $hash = $this->deterministicHash($entry);
            $priceGrosze = $this->deterministicPrice($entry, $locationCode, $minPrice, $maxPrice);
            $isZeroStock = $idx >= $zeroStartIndex;
            $isShortExpiry = isset($shortExpiryIndices[$idx]);

            $offer = $this->upsertOffer($owner, $shop, $location, $entry, $priceGrosze, 0);
            if ($offer->state !== OfferState::Published) {
                $offer = $this->publishOffer->handle($owner, $offer);
            }

            $vatRate = in_array($entry->area, [Area::Fauna, Area::Flora], true) ? VatRate::Rate8 : VatRate::Rate23;
            $costNet = min($priceGrosze, max(100, (int) round($priceGrosze * 0.55)));
            $itemName = mb_substr(trim($entry->name) !== '' ? trim($entry->name) : $entry->id, 0, 255);

            $existingStockItem = StockItem::where('shop_id', $shop->id)
                ->where('location_id', $location->id)
                ->where('area', $entry->area->value)
                ->where('legacy_id', $entry->id)
                ->where('variant_key', '')
                ->first();

            $stockItem = $this->saveStockItem->handle(
                actor: $owner,
                shop: $shop,
                data: new StockItemData(
                    locationId: $location->id,
                    name: $itemName,
                    area: $entry->area,
                    legacyId: $entry->id,
                    variant: '',
                    sku: mb_substr("{$locationCode}-{$entry->id}", 0, 64),
                    unit: StockUnit::Pcs,
                    vatRate: $vatRate,
                    retailPriceGrosze: $priceGrosze,
                    lastCostNetGrosze: $costNet,
                    sellableQty: 0,
                    quarantineQty: 0,
                    minQty: min(2, $maxQty),
                    tracksBatches: true,
                    active: true,
                    linkOfferId: $offer->stock_item_id === null ? $offer->id : null,
                ),
                stockItem: $existingStockItem,
            );

            if (! $isZeroStock && ! $stockItem->deliveryItems()->exists()) {
                $qty = min($maxQty, max(min(2, $maxQty), 2 + ($hash % 39)));
                $expiresAt = $isShortExpiry ? now()->addDays(5 + ($hash % 10)) : null;
                $batchCode = $isShortExpiry
                    ? "LOT-KR-{$entry->id}"
                    : ($entry->area === Area::Fauna ? "FAUNA-{$entry->id}" : "LOT-{$entry->id}");

                $deliveryLines[] = new DeliveryLineData(
                    stockItemId: $stockItem->id,
                    qty: $qty,
                    unitCostNetGrosze: $costNet,
                    vatRate: $vatRate,
                    expiresAt: $expiresAt,
                    toQuarantine: false,
                    batchCode: $batchCode,
                    originDocRef: $entry->area === Area::Fauna ? "PLW-TEST-{$entry->id}" : null,
                    retailPriceGrosze: $priceGrosze,
                    updateOfferPrice: true,
                );
            }
        }

        if ($deliveryLines !== []) {
            $batchHash = substr(hash('sha256', implode(',', array_map(
                static fn (DeliveryLineData $line): string => (string) $line->stockItemId,
                $deliveryLines,
            ))), 0, 12);

            $this->receiveDelivery->handle(
                actor: $owner,
                shop: $shop,
                data: new DeliveryData(
                    locationId: $location->id,
                    docNumber: "PZ-TEST-{$locationCode}-".strtoupper($batchHash),
                    issuedOn: now()->startOfDay(),
                    lines: $deliveryLines,
                    supplierId: $supplier->id,
                    receivedAt: now(),
                    note: "Dostawa testowa dla placówki {$locationCode}",
                    source: DeliverySource::Manual,
                    idempotencyKey: "seed-test-pz-{$locationCode}-{$batchHash}",
                ),
            );
        }

        foreach ($toConfirmEntries as $entry) {
            $hash = $this->deterministicHash($entry);
            $priceGrosze = $this->deterministicPrice($entry, $locationCode, $minPrice, $maxPrice);
            $qty = min($maxQty, max(min(2, $maxQty), 2 + ($hash % 39)));

            $existedBefore = Offer::where('shop_id', $shop->id)
                ->where('location_id', $location->id)
                ->where('area', $entry->area->value)
                ->where('legacy_id', $entry->id)
                ->where('variant_key', '')
                ->exists();

            $offer = $this->upsertOffer($owner, $shop, $location, $entry, $priceGrosze, $qty);
            if ($offer->state !== OfferState::Published) {
                $offer = $this->publishOffer->handle($owner, $offer);
            }

            if ($existedBefore && ! $offer->isManagedByBackoffice() && $offer->reserved_qty === 0 && $offer->free_qty !== $qty) {
                $this->setAvailableQuantity->handle(
                    actor: $owner,
                    offer: $offer,
                    expectedVersion: $offer->version,
                    newQty: $qty,
                    physicalConfirmed: true,
                    reason: 'Aktualizacja ilości oferty testowej',
                );
            }
        }
    }

    private function upsertOffer(
        User $owner,
        Shop $shop,
        Location $location,
        CatalogEntry $entry,
        int $priceGrosze,
        int $freeQty,
    ): Offer {
        $existing = Offer::where('shop_id', $shop->id)
            ->where('location_id', $location->id)
            ->where('area', $entry->area->value)
            ->where('legacy_id', $entry->id)
            ->where('variant_key', '')
            ->first();

        if ($existing !== null && $existing->valid_to->gt(now()->addDays(30))) {
            $validFrom = $existing->valid_from;
            $validTo = $existing->valid_to;
        } else {
            $validFrom = now()->subDay();
            $validTo = now()->addDays(90);
        }

        return $this->saveOffer->handle(
            actor: $owner,
            shop: $shop,
            data: new OfferData(
                locationId: $location->id,
                area: $entry->area,
                legacyId: $entry->id,
                variant: '',
                priceGrosze: $priceGrosze,
                validFrom: $validFrom,
                validTo: $validTo,
                freeQty: $freeQty,
            ),
            offer: $existing,
        );
    }

    private function deterministicHash(CatalogEntry $entry): int
    {
        return crc32($entry->area->value.':'.$entry->id) & 0x7FFFFFFF;
    }

    private function deterministicPrice(CatalogEntry $entry, string $locationCode, int $minBound, int $maxBound): int
    {
        [$minZl, $maxZl] = match ($entry->area) {
            Area::Fauna => Str::lower(trim($entry->fields['Typ'] ?? 'Ryba')) !== 'ryba' ? [6, 45] : [6, 80],
            Area::Flora => [8, 45],
            Area::Equipment => [25, 900],
            Area::Care => [15, 150],
            Area::Decorations => [15, 250],
        };

        $hash = $this->deterministicHash($entry);
        $zl = $minZl + ($hash % ($maxZl - $minZl + 1));
        $endings = [0, 50, 90, 99];
        $cents = $zl < $maxZl ? $endings[$hash % count($endings)] : 0;
        $warsawPrice = $zl * 100 + $cents;

        if ($locationCode === 'WAW') {
            return max($minBound, min($maxBound, $warsawPrice));
        }

        $minGrosze = max($minBound, $minZl * 100);
        $maxGrosze = min($maxBound, $maxZl * 100);

        $delta = 100 + (($hash >> 5) % 400);
        $signedDelta = (($hash >> 4) % 2 === 0) ? $delta : -$delta;
        $krakowPrice = max($minGrosze, min($maxGrosze, $warsawPrice + $signedDelta));

        if ($krakowPrice === $warsawPrice) {
            $krakowPrice = $warsawPrice + 100 <= $maxGrosze
                ? $warsawPrice + 100
                : max($minGrosze, $warsawPrice - 100);
        }

        return max($minBound, min($maxBound, $krakowPrice));
    }
}
