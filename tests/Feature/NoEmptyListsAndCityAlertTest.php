<?php

use App\Domain\IdentityAccess\Actions\DeleteAccount;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\RequestCityShopAlert;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SaveShippingMethod;
use App\Domain\Shops\Data\CityShopAlertData;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Data\ShippingMethodData;
use App\Domain\Shops\Models\CityShopAlert;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Notifications\CityShopOpenedNotice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

function start1CreateBatch(): Batch
{
    return Batch::create([
        'state' => Batch::ACTIVE,
        'active_slot' => 1,
        'checksum' => bin2hex(random_bytes(8)),
        'files' => [],
        'counts' => [],
        'errors' => [],
        'activated_at' => now()->subDay(),
    ]);
}

function start1AddItem(Batch $batch, Area $area, string $legacyId, string $name, int $position = 1): Entry
{
    $record = catalogRecord($area, $legacyId);
    $isLiving = in_array($area, [Area::Fauna, Area::Flora], true);

    return Entry::create([
        'batch_id' => $batch->id,
        'record_id' => $record->id,
        'position' => $position,
        'name_pl' => $isLiving ? $name : null,
        'name_latin' => null,
        'product_name' => $isLiving ? null : $name,
        'fields' => [],
        'tokens' => [],
        'search_text' => Catalog::fold($name.' '.$legacyId),
    ]);
}

function start1PublishShippingOffer(
    User $owner,
    Shop $shop,
    Location $location,
    string $legacyId,
    int $priceGrosze = 4500,
    ?int $promoPriceGrosze = null,
): Offer {
    $draft = app(SaveOffer::class)->handle($owner, $shop, new OfferData(
        locationId: $location->id,
        area: Area::Equipment,
        legacyId: $legacyId,
        variant: '',
        priceGrosze: $priceGrosze,
        validFrom: now()->subDays(5),
        validTo: now()->addDays(30),
        freeQty: 10,
        shippable: true,
        updateShippable: true,
    ));
    $offer = app(PublishOffer::class)->handle($owner, $draft);

    if ($promoPriceGrosze !== null) {
        DB::table('shop_offer_price_history')->insert([
            'offer_id' => $offer->id,
            'kind' => 'regular',
            'price_grosze' => $priceGrosze,
            'valid_from' => now()->subDays(10),
            'valid_to' => null,
        ]);

        $offer->forceFill([
            'promo_price_grosze' => $promoPriceGrosze,
            'promo_from' => now()->subHour(),
            'promo_to' => now()->addDays(5),
        ])->save();
    }

    return $offer->refresh();
}

it('pokazuje zamiennik wysyłkowy przy pustej okolicy na stronie głównej, w sklepie, wyszukiwarce, promocjach i usługach oraz komunikat z linkiem do Doradcy gdy brak ofert', function (): void {
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);
    $batch = start1CreateBatch();
    start1AddItem($batch, Area::Equipment, 'SP0001', 'Filtr Wysyłkowy Turbo', 1);

    // 1. Gdy nie ma żadnych ofert w bazie: komunikat z linkiem do Doradcy, bez pustej siatki
    $this->get('/')
        ->assertOk()
        ->assertSee('Przejdź do Doradcy')
        ->assertSee(route('advisor'), false);

    $this->get('/sklep')
        ->assertOk()
        ->assertSee('Przejdź do Doradcy')
        ->assertDontSee('<ul class="offer-card-grid">', false);

    // 2. Dodajemy sklep z wysyłką w Poznaniu i szukamy w pustej okolicy (Białystok)
    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Wysyłkowy Poznań');
    app(SaveShippingMethod::class)->handle($owner, $shop, $location, new ShippingMethodData('Kurier', 1500, 15000, true, 0));
    start1PublishShippingOffer($owner, $shop, $location, 'SP0001', 12000, promoPriceGrosze: 9900);

    // Strona główna z okolicą bez ofert (współrzędne Białegostoku w sesji)
    $this->withSession([
        'home_location' => [
            'source' => 'coords',
            'label' => 'Twoja lokalizacja',
            'city' => null,
            'lat' => 53.13,
            'lng' => 23.16,
            'radius' => 25,
        ],
    ])->get('/')
        ->assertOk()
        ->assertSee('W Twojej okolicy brak ofert, oto oferty z wysyłką')
        ->assertSee('Filtr Wysyłkowy Turbo')
        ->assertSee('Załóż konto, żeby dostać powiadomienie')
        ->assertSee(route('register'), false);

    // Katalog sklepu
    $this->get('/sklep?miasto=Bia%C5%82ystok')
        ->assertOk()
        ->assertSee('W Twojej okolicy brak ofert, oto oferty z wysyłką')
        ->assertSee('Filtr Wysyłkowy Turbo')
        ->assertSee('Załóż konto, żeby dostać powiadomienie');

    // Wyszukiwarka
    $this->get('/szukaj?q=Filtr&miasto=Bia%C5%82ystok')
        ->assertOk()
        ->assertSee('W Twojej okolicy brak ofert, oto oferty z wysyłką')
        ->assertSee('Filtr Wysyłkowy Turbo');

    // Promocje
    $this->get('/promocje?miasto=Bia%C5%82ystok')
        ->assertOk()
        ->assertSee('W Twojej okolicy brak ofert, oto oferty z wysyłką')
        ->assertSee('Filtr Wysyłkowy Turbo');

    // Usługi
    $this->get('/sklep/uslugi?miasto=Bia%C5%82ystok')
        ->assertOk()
        ->assertSee('W Twojej okolicy brak ofert, oto oferty z wysyłką')
        ->assertSee('Filtr Wysyłkowy Turbo');
});

it('obsługuje prośbę Powiadom mnie: gość, limit, UNIQUE, podgląd i usuwanie w /moje-konto, jednorazowa wysyłka po aktywacji placówki oraz kaskada przy usunięciu konta', function (): void {
    Notification::fake();
    shopSetting(SettingKey::CityShopAlertLimit, 3);
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    // 1. Gość nie może wysłać POST /powiadomienia-miasto
    $this->post(route('city-alerts.store'), ['city' => 'Białystok'])
        ->assertRedirect(route('login'));

    $user = User::factory()->create(['password' => Hash::make('TajneHaslo123!')]);
    $otherUser = User::factory()->create();

    // 2. Zalogowany widzi przycisk i zapisuje prośbę (UNIQUE po city_key)
    $this->actingAs($user)
        ->get('/sklep?miasto=Bia%C5%82ystok')
        ->assertOk()
        ->assertSee('Powiadom mnie, gdy pojawi się sklep w moim mieście');

    $this->actingAs($user)
        ->post(route('city-alerts.store'), ['city' => 'Białystok'])
        ->assertRedirect();

    // Powtórzenie z inną wielkością liter i bez polskich znaków nie tworzy duplikatu
    $this->actingAs($user)
        ->post(route('city-alerts.store'), ['city' => 'bialystok'])
        ->assertRedirect();

    expect(CityShopAlert::query()->where('user_id', $user->id)->count())->toBe(1);

    // 3. Limit z SettingKey::CityShopAlertLimit (domyślnie 3)
    app(RequestCityShopAlert::class)->handle($user, new CityShopAlertData('Olsztyn'));
    app(RequestCityShopAlert::class)->handle($user, new CityShopAlertData('Rzeszów'));

    expect(CityShopAlert::query()->where('user_id', $user->id)->count())->toBe(3);
    expect(fn () => app(RequestCityShopAlert::class)->handle($user, new CityShopAlertData('Lublin')))
        ->toThrow(ValidationException::class);

    // 4. Widoczność i usuwanie prośby w /moje-konto (cudzej usunąć nie można)
    $olsztynAlert = CityShopAlert::query()->where('user_id', $user->id)->where('city_key', 'olsztyn')->firstOrFail();

    $this->actingAs($user)
        ->get(route('account'))
        ->assertOk()
        ->assertSee('Powiadomienia o nowym sklepie w mieście')
        ->assertSee('Białystok')
        ->assertSee('Olsztyn')
        ->assertSee('Rzeszów');

    $this->flushSession();
    $this->actingAs($otherUser)
        ->delete(route('city-alerts.destroy', $olsztynAlert->id))
        ->assertNotFound();

    $this->flushSession();
    $this->actingAs($user)
        ->delete(route('city-alerts.destroy', $olsztynAlert->id))
        ->assertRedirect(route('account'));

    expect(CityShopAlert::query()->whereKey($olsztynAlert->id)->exists())->toBeFalse();

    // 5. Aktywacja placówki sklepu w Białymstoku wysyła jedno powiadomienie e-mail (afterCommit) i usuwa prośbę
    $shopOwner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle($shopOwner, 'Akwarium Podlasie', '5260250274', profileType: ShopProfile::ServiceProvider);
    $location = app(SaveLocation::class)->handle($shopOwner, $shop, new LocationData(
        name: 'Białystok Centrum',
        address: 'Lipowa 12',
        city: 'Białystok',
        active: true,
        latitude: 53.1325,
        longitude: 23.1688,
        postalCode: '15-427',
    ));

    Notification::assertSentToTimes($user, CityShopOpenedNotice::class, 1);
    Notification::assertSentTo($user, CityShopOpenedNotice::class, function (CityShopOpenedNotice $notice) use ($user): bool {
        $mail = $notice->toMail($user);

        return str_contains((string) $mail->subject, 'Białystok')
            && str_contains(implode("\n", $mail->introLines), 'Akwarium Podlasie');
    });
    expect(CityShopAlert::query()->where('user_id', $user->id)->where('city_key', 'bialystok')->exists())->toBeFalse();

    // Ponowna edycja tej placówki albo dodanie kolejnej placówki w tym mieście nie wysyła drugiego e-maila
    app(SaveLocation::class)->handle($shopOwner, $shop, new LocationData(
        name: 'Białystok II',
        address: 'Sienkiewicza 5',
        city: 'Białystok',
        active: true,
        latitude: 53.1350,
        longitude: 23.1700,
        postalCode: '15-427',
    ));
    Notification::assertSentToTimes($user, CityShopOpenedNotice::class, 1);

    // 6. Usunięcie konta usuwa pozostałe prośby kaskadowo
    expect(CityShopAlert::query()->where('user_id', $user->id)->count())->toBe(1);
    app(DeleteAccount::class)->handle($user, 'TajneHaslo123!');
    expect(CityShopAlert::query()->where('user_id', $user->id)->count())->toBe(0);
});
