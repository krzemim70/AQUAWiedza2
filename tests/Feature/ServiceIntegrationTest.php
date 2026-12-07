<?php

use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Actions\SubmitReview;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Data\ReviewData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Services\Actions\PublishServiceOffer;
use App\Domain\Shops\Services\Actions\SaveServiceOffer;
use App\Domain\Shops\Services\Actions\WithdrawServiceOffer;
use App\Domain\Shops\Services\Data\ServiceOfferData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;

/** @return array{0: Shop, 1: User, 2: Location, 3: ServiceOffer} */
function integrationService(string $nip = '5260250274', string $name = 'Aqua Serwis', string $title = 'Serwis akwarium 200 l'): array
{
    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle($owner, $name, $nip, profileType: ShopProfile::ServiceProvider);
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData('Baza', 'Morska 10', 'Poznań', latitude: 52.4064, longitude: 16.9252));
    $shop->refresh();
    $category = ServiceCategory::query()->where('slug', 'serwis-i-czyszczenie')->firstOrFail();
    $draft = app(SaveServiceOffer::class)->handle($owner, $shop, new ServiceOfferData(
        locationId: $location->id,
        categoryId: $category->id,
        title: $title,
        description: 'Czyszczenie szyb, podłoża i filtra oraz podmiana wody.',
        priceFromGrosze: 25000,
        priceToGrosze: 40000,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Both,
        serviceRadiusKm: 30,
        travelFeeGrosze: 0,
        leadTimeLabel: '2 dni',
    ));

    return [$shop, $owner, $location, app(PublishServiceOffer::class)->handle($owner, $draft)];
}

function integrationRequest(ServiceOffer $offer, ?User $customer, ServiceRequestState $state = ServiceRequestState::Completed): ServiceRequest
{
    return ServiceRequest::create([
        'service_offer_id' => $offer->id,
        'shop_id' => $offer->shop_id,
        'user_id' => $customer?->id,
        'state' => $state,
        'service_title' => $offer->title,
        'price_from_grosze' => 25000,
        'price_unit' => ServicePriceUnit::Service,
        'service_mode' => ServiceMode::Both,
        'city' => 'Poznań',
        'finished_at' => $state->isFinal() ? now() : null,
    ]);
}

it('pozwala ocenić firmę tylko po zrealizowanej usłudze i tylko raz, a gościowi nie pozwala', function (): void {
    [, , , $offer] = integrationService();
    $customer = aquarist();
    $open = integrationRequest($offer, $customer, ServiceRequestState::Accepted);
    $done = integrationRequest($offer, $customer);
    $guest = integrationRequest($offer, null);

    $this->get(route('account.service-requests.review.create', $done->id))->assertRedirect(route('login'));

    $this->actingAs($customer)->get(route('account.service-requests.review.create', $open->id))->assertForbidden();
    $this->get(route('account.service-requests.show', $done->id))->assertOk()->assertSee('Oceń firmę');
    $this->get(route('account.service-requests.review.create', $done->id))->assertOk()->assertSee('Ocena sklepu');

    $this->post(route('account.service-requests.review.store', $done->id), ['rating' => '5', 'comment' => 'Solidnie.'])
        ->assertRedirect(route('account.service-requests.show', $done->id));
    $this->assertDatabaseHas('shop_reviews', ['service_request_id' => $done->id, 'order_id' => null, 'rating' => 5, 'customer_id' => $customer->id]);

    $this->post(route('account.service-requests.review.store', $done->id), ['rating' => '1'])->assertForbidden();
    $this->get(route('account.service-requests.show', $done->id))->assertDontSee('Oceń firmę');
    expect(Review::count())->toBe(1);

    $other = aquarist();
    $this->actingAs($other)->get(route('account.service-requests.review.create', $done->id))->assertNotFound();

    expect(fn () => app(SubmitReview::class)->handle($customer, $guest, new ReviewData(4)))->toThrow(AuthorizationException::class);
});

it('odmawia opinii po upływie okna z ustawienia', function (): void {
    [, , , $offer] = integrationService();
    $customer = aquarist();
    $done = integrationRequest($offer, $customer);
    $done->update(['finished_at' => now()->subDays(31)]);

    $this->actingAs($customer)->get(route('account.service-requests.review.create', $done->id))->assertForbidden();
});

it('wystawia JSON-LD Service z usługodawcą, obszarem i ceną od, a ocenę dodaje dopiero od progu opinii', function (): void {
    [$shop, , , $offer] = integrationService();

    $extract = function () use ($offer): array {
        $html = $this->get(route('services.show', [$offer->id, $offer->slug]))->assertOk()->getContent();
        preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m);

        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR)['@graph'];
    };

    [$breadcrumbs, $service] = $extract();
    expect($breadcrumbs['@type'])->toBe('BreadcrumbList')
        ->and(end($breadcrumbs['itemListElement'])['name'])->toBe($offer->title)
        ->and($service['@type'])->toBe('Service')
        ->and($service['name'])->toBe($offer->title)
        ->and($service['provider']['@type'])->toBe('LocalBusiness')
        ->and($service['provider']['address']['addressLocality'])->toBe('Poznań')
        ->and($service['provider'])->not->toHaveKey('aggregateRating')
        ->and($service['areaServed']['@type'])->toBe('GeoCircle')
        ->and($service['areaServed']['geoRadius'])->toBe(30000)
        ->and($service['offers']['priceSpecification']['minPrice'])->toBe('250.00')
        ->and($service['offers']['priceSpecification']['maxPrice'])->toBe('400.00')
        ->and($service['offers']['priceSpecification']['priceCurrency'])->toBe('PLN');

    foreach ([5, 4, 5] as $rating) {
        Review::create(['shop_id' => $shop->id, 'rating' => $rating]);
    }

    expect($extract()[1]['provider']['aggregateRating']['reviewCount'])->toBe(3);
});

it('publikuje podmapę usług z aktywnymi usługami i kategoriami, bez wycofanych, i respektuje ustawienie', function (): void {
    [, $owner, , $offer] = integrationService();
    [, $owner2, , $other] = integrationService('5252248481', 'Drugi Serwis', 'Opieka nad rybami');
    Cache::flush();

    $index = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($index)->toContain('<loc>'.route('sitemap.services').'</loc>');

    $xml = $this->get('/sitemap-services.xml')->assertOk()->getContent();
    expect(simplexml_load_string($xml))->not->toBeFalse()
        ->and($xml)->toContain(
            route('services.index'),
            route('services.category', 'serwis-i-czyszczenie'),
            route('services.show', [$offer->id, $offer->slug]),
            route('services.show', [$other->id, $other->slug]),
        );

    app(WithdrawServiceOffer::class)->handle($owner2, $other);
    $xml = $this->get('/sitemap-services.xml')->assertOk()->getContent();
    expect($xml)->toContain(route('services.show', [$offer->id, $offer->slug]))
        ->not->toContain(route('services.show', [$other->id, $other->slug]));

    app(WithdrawServiceOffer::class)->handle($owner, $offer);
    $this->get('/sitemap-services.xml')->assertNotFound();
    expect($this->get('/sitemap.xml')->getContent())->not->toContain(route('sitemap.services'));
});

it('wyłącza podmapę usług ustawieniem seo.sitemap.sections', function (): void {
    integrationService();
    shopSetting(SettingKey::SeoSitemapSections, [...SettingKey::SeoSitemapSections->default(), 'services' => false]);

    $this->get('/sitemap-services.xml')->assertNotFound();
    expect($this->get('/sitemap.xml')->getContent())->not->toContain(route('sitemap.services'));
});

it('pokazuje sekcję usług na stronie firmy tylko gdy ma aktywne usługi', function (): void {
    [$shop, $owner, , $offer] = integrationService();

    $this->get(route('shops.show', $shop->slug))->assertOk()
        ->assertSee('Usługi firmy')->assertSee($offer->title);

    app(WithdrawServiceOffer::class)->handle($owner, $offer);
    $this->get(route('shops.show', $shop->slug))->assertOk()->assertDontSee('Usługi firmy');
});
