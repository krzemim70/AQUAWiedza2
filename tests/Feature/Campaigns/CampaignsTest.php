<?php

use App\Domain\Advisor\Actions\RunGuidedAdvisor;
use App\Domain\Advisor\Actions\RunTank;
use App\Domain\Advisor\Engine\Answer;
use App\Domain\Advisor\Engine\PhBand;
use App\Domain\Advisor\Engine\Question;
use App\Domain\Advisor\Engine\Result;
use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Advisor\Engine\TankProfile;
use App\Domain\Advisor\Engine\TemperatureBand;
use App\Domain\Campaigns\Actions\EndCampaign;
use App\Domain\Campaigns\Actions\PublishCampaign;
use App\Domain\Campaigns\Actions\SaveCampaign;
use App\Domain\Campaigns\Contracts\Campaigns;
use App\Domain\Campaigns\Data\CampaignData;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\ApproveOrder;
use App\Domain\Shops\Actions\ChangeCart;
use App\Domain\Shops\Actions\EndOfferPromotion;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Actions\SetOfferPromotion;
use App\Domain\Shops\Actions\SubmitCart;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\OfferData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Offer;
use App\Domain\Shops\Models\Shop;
use App\Filament\Auth\AdminLogin;
use App\Filament\Resources\Campaigns\CampaignResource;
use App\Filament\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Resources\Campaigns\Pages\ListCampaigns;
use App\Filament\Shop\Resources\Offers\Pages\ListOffers;
use App\Filament\StatusBadges;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 30]);
    Carbon::setTestNow('2026-12-10 10:00:00');
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: User, 1: array<string, string>} */
function campaignAdminSession(): array
{
    $secret = 'JBSWY3DPEHPK3PXP';
    $admin = User::factory()->admin()->create();
    $admin->saveAppAuthenticationSecret($secret);

    return [$admin, [AdminLogin::VERIFIED_SECRET => hash('sha256', $secret)]];
}

/** @return array{0: User, 1: Shop, 2: Location, 3: Offer, 4: string} */
function campaignShopOffer(
    int $price = 2000,
    string $nip = '5260250274',
    string $shopName = 'Sklep Wodny',
    string $city = 'Poznań',
    Area $area = Area::Fauna,
    ?string $legacyId = null,
    int $qty = 5,
    string $variant = '',
): array {
    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle($owner, $shopName, $nip);
    [$lat, $lng, $postalCode] = match (mb_strtolower($city)) {
        'kraków', 'krakow' => [50.0647, 19.9450, '31-019'],
        'warszawa' => [52.2297, 21.0122, '00-001'],
        'gdańsk', 'gdansk' => [54.3520, 18.6466, '80-827'],
        'wrocław', 'wroclaw' => [51.1079, 17.0385, '50-101'],
        default => [52.4064, 16.9252, '61-001'],
    };
    $loc = app(SaveLocation::class)->handle($owner, $shop, new LocationData(
        name: 'Główna',
        address: 'Rynek 1',
        city: $city,
        latitude: $lat,
        longitude: $lng,
        postalCode: $postalCode,
    ));
    $id = $legacyId ?? app(Catalog::class)->snapshot($area)[0]->id;

    $offer = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($loc->id, $area, $id, $variant, $price, now()->subHour(), now()->addDays(200), $qty),
    );
    $offer = app(PublishOffer::class)->handle($owner, $offer);

    return [$owner, $shop, $loc, $offer, $id];
}

it('manages the full campaign lifecycle in /admin/kampanie with default threshold, locks after publish, tabs, search, badge and audit log', function (): void {
    shopSetting(SettingKey::CampaignMinDiscount, 15);
    [$admin, $adminSession] = campaignAdminSession();
    $regularUser = User::factory()->create();

    // Zwykły użytkownik nie ma dostępu do /admin/kampanie ani akcji domenowych
    $this->actingAs($regularUser)->get('/admin/kampanie')->assertForbidden();
    expect(fn () => app(SaveCampaign::class)->handle(
        $regularUser,
        new CampaignData('wiosna', 'Wiosna', null, 'Wiosna', now()->addDay(), now()->addDays(10), 15),
    ))->toThrow(AuthorizationException::class);

    // StatusBadges obsługuje wszystkie stany kampanii
    expect(StatusBadges::color(CampaignState::Draft))->toBe('gray')
        ->and(StatusBadges::color(CampaignState::Published))->toBe('success')
        ->and(StatusBadges::color(CampaignState::Ended))->toBe('danger')
        ->and(StatusBadges::icon(CampaignState::Published))->not->toBeNull();

    // Walidacja plakietki: bez procentu i hasła „najtaniej”
    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('zla-plakietka', 'Zła plakietka', null, 'Rabat -20%', now()->addDay(), now()->addDays(5), 10),
    ))->toThrow(ValidationException::class);
    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('zla-plakietka-2', 'Zła plakietka 2', null, 'Najtaniej w mieście', now()->addDay(), now()->addDays(5), 10),
    ))->toThrow(ValidationException::class);

    // Utworzenie szkicu przez formularz Filament z domyślnym progiem z ustawień
    Filament::setCurrentPanel('admin');
    $this->actingAs($admin, 'admin');

    $start = now()->subHour();
    $end = now()->addDays(14);

    Livewire::test(CreateCampaign::class)
        ->assertSchemaStateSet(['min_discount_percent' => 15])
        ->fillForm([
            'name' => 'Wiosna w akwarium',
            'slug' => 'wiosna-w-akwarium',
            'badge_text' => 'Wiosna w akwarium',
            'description' => 'Sezonowe obniżki cen w lokalnych sklepach akwarystycznych.',
            'starts_at' => $start->copy()->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i:s'),
            'ends_at' => $end->copy()->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i:s'),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $campaign = Campaign::query()->where('slug', 'wiosna-w-akwarium')->firstOrFail();
    expect($campaign->state)->toBe(CampaignState::Draft)
        ->and($campaign->min_discount_percent)->toBe(15)
        ->and($campaign->created_by)->toBe($admin->id)
        ->and(CampaignResource::getNavigationBadge())->toBeNull();

    // Publikacja przez akcję na liście
    Livewire::test(ListCampaigns::class)
        ->assertCanSeeTableRecords([$campaign])
        ->set('activeTab', 'draft')
        ->assertCanSeeTableRecords([$campaign])
        ->set('activeTab', 'all')
        ->callTableAction('publish', $campaign)
        ->assertHasNoTableActionErrors();

    $campaign->refresh();
    expect($campaign->state)->toBe(CampaignState::Published)
        ->and(CampaignResource::getNavigationBadge())->toBe('1')
        ->and(CampaignResource::getNavigationBadgeColor())->toBe('success')
        ->and(CampaignResource::getGloballySearchableAttributes())->toContain('name', 'slug')
        ->and(CampaignResource::getGlobalSearchResultDetails($campaign)['Adres'])->toBe('/promocje/wiosna-w-akwarium');

    // Zakładka Trwające widzi opublikowaną kampanię
    Livewire::test(ListCampaigns::class)
        ->set('activeTab', 'active')
        ->assertCanSeeTableRecords([$campaign]);

    // Blokada zawężania dat, zmiany slug i podnoszenia progu po publikacji
    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('inny-slug', $campaign->name, $campaign->description, $campaign->badge_text, $campaign->starts_at, $campaign->ends_at, 15),
        $campaign,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData($campaign->slug, $campaign->name, $campaign->description, $campaign->badge_text, $campaign->starts_at->copy()->addHour(), $campaign->ends_at, 15),
        $campaign,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData($campaign->slug, $campaign->name, $campaign->description, $campaign->badge_text, $campaign->starts_at, $campaign->ends_at->copy()->subHour(), 15),
        $campaign,
    ))->toThrow(ValidationException::class);

    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData($campaign->slug, $campaign->name, $campaign->description, $campaign->badge_text, $campaign->starts_at, $campaign->ends_at, 20),
        $campaign,
    ))->toThrow(ValidationException::class);

    // Rozszerzenie okna i obniżenie progu na opublikowanej kampanii są dozwolone
    $updated = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData($campaign->slug, $campaign->name, $campaign->description, $campaign->badge_text, $campaign->starts_at->copy()->subHour(), $campaign->ends_at->copy()->addDay(), 10),
        $campaign,
    );
    expect($updated->min_discount_percent)->toBe(10);

    // Podgląd /admin/kampanie/{record}/edit (układ 2/3 + 1/3 i sekcja podpiętych ofert przez kontrakt)
    [$owner, , , $offer] = campaignShopOffer(2000);
    Carbon::setTestNow('2026-12-11 10:00:00');
    app(SetOfferPromotion::class)->handle($owner, $offer, 1700, now(), now()->addDays(5), $updated->id);

    $this->actingAs($admin, 'admin')
        ->withSession($adminSession)
        ->get("/admin/kampanie/{$updated->id}/edit")
        ->assertOk()
        ->assertSee('Podpięte oferty')
        ->assertSee('Sklep Wodny')
        ->assertSee('17,00 zł');

    // Ręczne zakończenie wymaga powodu i nie zmienia ceny promocyjnej oferty sklepu
    expect(fn () => app(EndCampaign::class)->handle($admin, $updated, '   '))
        ->toThrow(ValidationException::class);

    Livewire::test(EditCampaign::class, ['record' => $updated->getKey()])
        ->callAction('end', ['reason' => 'Wyczerpanie puli kampanii'])
        ->assertHasNoActionErrors();

    $updated->refresh();
    expect($updated->state)->toBe(CampaignState::Ended)
        ->and(CampaignResource::getNavigationBadge())->toBeNull();

    // Edycja zakończonej kampanii jest zablokowana
    expect(fn () => app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData($updated->slug, 'Nowa nazwa', null, 'Plakietka', $updated->starts_at, $updated->ends_at, 10),
        $updated,
    ))->toThrow(ValidationException::class);

    // Promocja oferty nadal obowiązuje jako zwykła promocja sklepu bez plakietki kampanii
    $publicOffer = app(PublicOffers::class)->forOffers([$offer->id])[$offer->id];
    expect($publicOffer->priceGrosze)->toBe(1700)
        ->and($publicOffer->promoEndsAt)->not->toBeNull()
        ->and($publicOffer->campaignId)->toBeNull()
        ->and($publicOffer->campaignBadge)->toBeNull();

    // Wpisy w activity_log w kanale campaigns
    $logs = Activity::query()->where('log_name', 'campaigns')->orderBy('id')->get();
    expect($logs->pluck('event')->all())->toBe(['created', 'published', 'updated', 'ended'])
        ->and($logs->last()->getProperty('reason'))->toBe('Wyczerpanie puli kampanii');
});

it('validates campaign discount in grosze, window and state in SetOfferPromotion, SaveOffer, EndOfferPromotion and shop panel', function (): void {
    $admin = User::factory()->admin()->create();
    [$owner, $shop, $loc, $offer] = campaignShopOffer(2000);

    $draft = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('szkic-kampanii', 'Szkic kampanii', null, 'Szkic', now()->addDay(), now()->addDays(10), 15),
    );
    $published = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('akcja-15', 'Akcja 15', 'Opis akcji', 'Akcja wiosenna', now()->addDay(), now()->addDays(10), 15),
    );
    $published = app(PublishCampaign::class)->handle($admin, $published);

    $ended = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('zakonczona', 'Zakończona', null, 'Koniec', now()->addDay(), now()->addDays(10), 15),
    );
    $ended = app(PublishCampaign::class)->handle($admin, $ended);
    $ended = app(EndCampaign::class)->handle($admin, $ended, 'Test zakończenia');

    // Szkic i zakończona kampania są odrzucane
    expect(fn () => app(SetOfferPromotion::class)->handle($owner, $offer, 1700, now()->addDays(2), now()->addDays(5), $draft->id))
        ->toThrow(ValidationException::class);
    expect(fn () => app(SetOfferPromotion::class)->handle($owner, $offer, 1700, now()->addDays(2), now()->addDays(5), $ended->id))
        ->toThrow(ValidationException::class);

    // Okno poza zakresem kampanii jest odrzucane
    expect(fn () => app(SetOfferPromotion::class)->handle($owner, $offer, 1700, now()->addHours(12), now()->addDays(5), $published->id))
        ->toThrow(ValidationException::class);
    expect(fn () => app(SetOfferPromotion::class)->handle($owner, $offer, 1700, now()->addDays(2), now()->addDays(11), $published->id))
        ->toThrow(ValidationException::class);

    // 17,50 zł przy regularnej 20,00 zł to 12,5% < 15%, odrzucone
    expect(fn () => app(SetOfferPromotion::class)->handle($owner, $offer, 1750, now()->addDays(2), now()->addDays(5), $published->id))
        ->toThrow(ValidationException::class);

    // 17,00 zł przy regularnej 20,00 zł to dokładnie 15%, przechodzi
    app(SetOfferPromotion::class)->handle($owner, $offer, 1700, now()->addDays(2), now()->addDays(5), $published->id);
    expect($offer->refresh()->campaign_id)->toBe($published->id)
        ->and($offer->promo_price_grosze)->toBe(1700);

    // Obniżenie ceny regularnej w SaveOffer poniżej progu kampanii jest odrzucane (19,00 zł -> 17,00 zł to 10,5% < 15%)
    expect(fn () => app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($loc->id, $offer->area, $offer->legacy_id, '', 1900, $offer->valid_from, $offer->valid_to),
        $offer,
    ))->toThrow(ValidationException::class);

    // Podniesienie ceny regularnej przechodzi
    $offer = app(SaveOffer::class)->handle(
        $owner,
        $shop,
        new OfferData($loc->id, $offer->area, $offer->legacy_id, '', 2200, $offer->valid_from, $offer->valid_to),
        $offer,
    );
    expect($offer->price_grosze)->toBe(2200);

    // Zakończenie nierozpoczętej promocji czyści campaign_id
    app(EndOfferPromotion::class)->handle($owner, $offer);
    expect($offer->refresh()->campaign_id)->toBeNull()
        ->and($offer->promo_price_grosze)->toBeNull();

    // Kontrakt forShopSelection zwraca tylko opublikowaną, niewygasłą kampanię
    expect(array_map(fn ($c) => $c->id, app(Campaigns::class)->forShopSelection()))->toBe([$published->id]);

    // Panel sklepu: akcja promo pozwala przypiąć kampanię
    inShopPanel($shop, $owner);
    Livewire::test(ListOffers::class)
        ->callTableAction('promo', $offer, [
            'campaign_id' => $published->id,
            'promo_price' => '18.00',
            'promo_from' => now()->addDays(2),
            'promo_to' => now()->addDays(5),
        ])
        ->assertHasNoTableActionErrors();

    expect($offer->refresh()->campaign_id)->toBe($published->id)
        ->and($offer->promo_price_grosze)->toBe(1800);
});

it('renders /promocje and /promocje/{slug} strictly with 30-day price history, no strikethrough or percent, and supports city and area filters', function (): void {
    $admin = User::factory()->admin()->create();
    $faunaIds = faunaIds(3);
    $floraId = app(Catalog::class)->snapshot(Area::Flora)[0]->id;

    // Oferty opublikowane 35 dni wcześniej, aby miały pełną 30-dniową historię cen przed startem promocji
    [$ownerPoznan, , , $offerPoznan] = campaignShopOffer(2000, '5260250274', 'Rafa Poznań', 'Poznań', Area::Fauna, $faunaIds[0], 5, 'Młode');
    [$ownerKrakow, , , $offerKrakow] = campaignShopOffer(3000, '7740001454', 'Flora Kraków', 'Kraków', Area::Flora, $floraId, 4);
    [$ownerZero, , , $offerZeroQty] = campaignShopOffer(2000, '1234563218', 'Zero Stan', 'Poznań', Area::Fauna, $faunaIds[1], 0);
    [$ownerNoHist, , , $offerNoHistory] = campaignShopOffer(2000, '6340134211', 'Bez Historii', 'Poznań', Area::Fauna, $faunaIds[2], 6);

    // Przesuwamy zegar o 35 dni, tworzymy aktywną kampanię oraz szkic i zakończoną kampanię
    Carbon::setTestNow('2027-01-14 10:00:00');

    $campaign = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('zimowe-obnizki', 'Zimowe obniżki', 'Rzeczowy opis zimowej kampanii.', 'Zima w akwarium', now()->subHour(), now()->addDays(10), 15),
    );
    $campaign = app(PublishCampaign::class)->handle($admin, $campaign);

    $draft = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('szkic-ukryty', 'Szkic ukryty', null, 'Szkic', now()->subHour(), now()->addDays(10), 10),
    );
    $ended = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('zakonczona-ukryta', 'Zakończona ukryta', null, 'Koniec', now()->subHour(), now()->addDays(10), 10),
    );
    $ended = app(PublishCampaign::class)->handle($admin, $ended);
    $ended = app(EndCampaign::class)->handle($admin, $ended, 'Zamknięta');

    // 1) Oferta w Poznaniu przypięta do aktywnej kampanii (z 30-dniową historią cen)
    app(SetOfferPromotion::class)->handle($ownerPoznan, $offerPoznan, 1700, now(), now()->addDays(5), $campaign->id);
    // 2) Oferta w Krakowie ze zwykłą promocją bez kampanii (z 30-dniową historią cen)
    app(SetOfferPromotion::class)->handle($ownerKrakow, $offerKrakow, 2400, now(), now()->addDays(5));
    // 3) Oferta z free_qty = 0 przypięta do kampanii, nie powinna się pojawić
    app(SetOfferPromotion::class)->handle($ownerZero, $offerZeroQty, 1600, now(), now()->addDays(5), $campaign->id);
    // 4) Oferta bez historii cen sprzed startu promocji, nie może się pojawić na /promocje ani /promocje/{slug}
    app(SetOfferPromotion::class)->handle($ownerNoHist, $offerNoHistory, 1600, now(), now()->addDays(5), $campaign->id);
    DB::table('shop_offer_price_history')->where('offer_id', $offerNoHistory->id)->delete();

    // Brak historii cen wyklucza również oznaczenie kampanii w PublicOffers
    $noHistoryDto = app(PublicOffers::class)->forOffers([$offerNoHistory->id])[$offerNoHistory->id];
    expect($noHistoryDto->promoEndsAt)->toBeNull()
        ->and($noHistoryDto->campaignBadge)->toBeNull();

    // Strona /promocje (gość, Cała Polska)
    $indexResponse = $this->get('/promocje')->assertOk();
    $indexHtml = $indexResponse->getContent();
    expect($indexHtml)
        ->toContain('Zimowe obniżki')
        ->toContain('Rafa Poznań')
        ->toContain('Flora Kraków')
        ->toContain("17,00\u{00A0}zł")
        ->toContain('Zima w akwarium · Promocja do 19.01')
        ->toContain("Najniższa cena z 30 dni przed obniżką: 20,00\u{00A0}zł")
        ->not->toContain('Zero Stan')
        ->not->toContain('Bez Historii')
        ->not->toContain('<s>')
        ->not->toContain('<del')
        ->not->toContain('line-through')
        ->not->toContain('%');

    // Strona /promocje/{slug} pokazuje wyłącznie oferty tej kampanii
    $showResponse = $this->get('/promocje/zimowe-obnizki')->assertOk();
    $showHtml = $showResponse->getContent();
    expect($showHtml)
        ->toContain('Zimowe obniżki')
        ->toContain('Rafa Poznań')
        ->toContain('Zima w akwarium · Promocja do 19.01')
        ->toContain("Najniższa cena z 30 dni przed obniżką: 20,00\u{00A0}zł")
        ->not->toContain('Flora Kraków')
        ->not->toContain('Zero Stan')
        ->not->toContain('Bez Historii')
        ->not->toContain('<s>')
        ->not->toContain('<del')
        ->not->toContain('line-through')
        ->not->toContain('%');

    // Filtr po mieście z konta użytkownika oraz nadpisanie parametrem ?miasto=
    $userPoznan = User::factory()->create(['city' => 'Poznań']);
    $this->actingAs($userPoznan)->get('/promocje')
        ->assertOk()
        ->assertSee('Rafa Poznań')
        ->assertDontSee('Flora Kraków')
        ->assertSee('Dodaj do koszyka');

    $this->actingAs($userPoznan)->get('/promocje?miasto=wszystkie')
        ->assertOk()
        ->assertSee('Rafa Poznań')
        ->assertSee('Flora Kraków');

    $this->get('/promocje?miasto=Kraków')
        ->assertOk()
        ->assertSee('Flora Kraków')
        ->assertDontSee('Rafa Poznań');

    $this->get('/promocje?miasto=Gdańsk')
        ->assertOk()
        ->assertSee('Brak aktywnych promocji w wybranym mieście.');

    // Filtr po obszarze katalogu
    $this->get('/promocje?miasto=wszystkie&obszar=flora')
        ->assertOk()
        ->assertSee('Flora Kraków')
        ->assertDontSee('Rafa Poznań');

    // Nieaktywne / szkicowe / zakończone / nieistniejące kampanie zwracają 404
    $this->get('/promocje/'.$draft->slug)->assertNotFound();
    $this->get('/promocje/'.$ended->slug)->assertNotFound();
    $this->get('/promocje/nieistniejaca-kampania')->assertNotFound();

    // Sitemap zawiera /promocje
    $this->get('/sitemap-promotions.xml')
        ->assertOk()
        ->assertSee(route('promotions.index'), false);
});

it('never changes Advisor TankEngine or Guide ranking order when a lower-fit species has an active campaign promotion', function (): void {
    $admin = User::factory()->admin()->create();
    $profile = new TankProfile(TankBand::Medium, null, TemperatureBand::Warm, PhBand::Neutral, 'Ogólne / Towarzyskie');

    // 1) Kolejność TankEngine przed kampanią
    $tankBefore = app(RunTank::class)->handle($profile);
    $tankOrderBefore = array_map(fn ($m) => $m->record->id, $tankBefore->matches);
    expect(count($tankOrderBefore))->toBeGreaterThan(2);

    // Wybieramy gatunek z niższym dopasowaniem (nie pierwszy w rankingu)
    $lowerFitTankSpecies = $tankOrderBefore[array_key_last($tankOrderBefore)];

    // 2) Kolejność Guide przed kampanią (pełna ścieżka dla fauny)
    $runGuide = app(RunGuidedAdvisor::class);
    $answers = [new Answer('goal', 'fauna')];
    $batch = null;
    while (true) {
        $step = $runGuide->handle($answers, $batch);
        $batch = $step->batch;
        if ($step->step instanceof Result) {
            break;
        }
        expect($step->step)->toBeInstanceOf(Question::class);
        $answers[] = new Answer($step->step->key, $step->step->options[0]->code);
    }
    /** @var Result $guideResultBefore */
    $guideResultBefore = $step->step;
    $guideOrderBefore = array_map(fn ($c) => $c->id, $guideResultBefore->shortlist);
    expect(count($guideOrderBefore))->toBeGreaterThan(1);
    $lowerFitGuideSpecies = $guideOrderBefore[array_key_last($guideOrderBefore)];

    // Tworzymy aktywną kampanię i podpinamy głębokie promocje do obu słabszych gatunków
    [$ownerA, , , $offerTank] = campaignShopOffer(2000, '5260250274', 'Sklep Alfa', 'Poznań', Area::Fauna, $lowerFitTankSpecies, 10);
    [$ownerB, , , $offerGuide] = campaignShopOffer(2000, '7740001454', 'Sklep Beta', 'Poznań', Area::Fauna, $lowerFitGuideSpecies, 10);

    Carbon::setTestNow('2026-12-15 10:00:00');
    $campaign = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('kampania-doradca', 'Kampania testowa', null, 'Kampania', now()->subHour(), now()->addDays(10), 20),
    );
    $campaign = app(PublishCampaign::class)->handle($admin, $campaign);

    app(SetOfferPromotion::class)->handle($ownerA, $offerTank, 1000, now(), now()->addDays(5), $campaign->id);
    app(SetOfferPromotion::class)->handle($ownerB, $offerGuide, 1000, now(), now()->addDays(5), $campaign->id);

    // Upewniamy się, że promocje w kampanii są publicznie widoczne
    expect(app(PublicOffers::class)->promoted('Poznań', $campaign->id))->not->toBeEmpty();

    // 3) Kolejność TankEngine i Guide po podpięciu aktywnej kampanii musi być IDENTYCZNA
    $tankAfter = app(RunTank::class)->handle($profile);
    $tankOrderAfter = array_map(fn ($m) => $m->record->id, $tankAfter->matches);
    expect($tankOrderAfter)->toBe($tankOrderBefore);

    $guideAfterStep = $runGuide->handle($answers, $batch);
    expect($guideAfterStep->step)->toBeInstanceOf(Result::class);
    /** @var Result $guideResultAfter */
    $guideResultAfter = $guideAfterStep->step;
    expect(array_map(fn ($c) => $c->id, $guideResultAfter->shortlist))->toBe($guideOrderBefore)
        ->and(array_map(fn ($c) => $c->id, $guideResultAfter->cards))->toBe(array_map(fn ($c) => $c->id, $guideResultBefore->cards));
});

it('approves an order placed during a campaign after the campaign has ended at the original checkout price', function (): void {
    Notification::fake();
    $admin = User::factory()->admin()->create();
    [$owner, , , $offer] = campaignShopOffer(2000);
    $customer = aquarist();

    Carbon::setTestNow('2026-12-15 10:00:00');
    $campaign = app(SaveCampaign::class)->handle(
        $admin,
        new CampaignData('kampania-zamowienie', 'Kampania zamówienie', null, 'Kampania', now()->subHour(), now()->addDays(5), 15),
    );
    $campaign = app(PublishCampaign::class)->handle($admin, $campaign);

    app(SetOfferPromotion::class)->handle($owner, $offer, 1600, now(), now()->addDays(3), $campaign->id);

    app(ChangeCart::class)->handle($customer, $offer->id, 2);
    [$order] = app(SubmitCart::class)->handle($customer, 'klucz-kampania-01', '600 100 200', livingNoticeAccepted: true);

    expect($order->total_grosze)->toBe(3200)
        ->and($order->items[0]->price_grosze)->toBe(1600)
        ->and($order->items[0]->regular_price_grosze)->toBe(2000);

    // Kończymy kampanię i przesuwamy czas po zakończeniu promocji
    app(EndCampaign::class)->handle($admin, $campaign, 'Zakończenie przed czasem');
    Carbon::setTestNow('2026-12-20 10:00:00');

    $approved = app(ApproveOrder::class)->handle($owner, $order);
    expect($approved->state->value)->toBe('confirmed')
        ->and($approved->items()->first()->price_grosze)->toBe(1600)
        ->and($approved->total_grosze)->toBe(3200);
});
