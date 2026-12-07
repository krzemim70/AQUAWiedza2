<?php

use App\Domain\IdentityAccess\Actions\DeleteAccount;
use App\Domain\IdentityAccess\Actions\ExportAccount;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Models\PushSubscription;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Actions\SaveLocation;
use App\Domain\Shops\Data\LocationData;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Notifications\ServiceRequestNotice;
use App\Domain\Shops\Services\Actions\CancelServiceRequest;
use App\Domain\Shops\Services\Actions\CompleteServiceRequest;
use App\Domain\Shops\Services\Actions\DecideServiceRequest;
use App\Domain\Shops\Services\Actions\MarkServiceRequestMessagesRead;
use App\Domain\Shops\Services\Actions\PseudonymizeServiceRequests;
use App\Domain\Shops\Services\Actions\PublishServiceOffer;
use App\Domain\Shops\Services\Actions\SaveServiceOffer;
use App\Domain\Shops\Services\Actions\SendServiceRequestMessage;
use App\Domain\Shops\Services\Actions\SubmitServiceRequest;
use App\Domain\Shops\Services\Data\ServiceOfferData;
use App\Domain\Shops\Services\Data\ServiceRequestMessageData;
use App\Domain\Shops\Services\Data\SubmitServiceRequestData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceMode;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServicePriceUnit;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessage;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Domain\Shops\Services\ServiceRequestMessages;
use App\Filament\Shop\Resources\ServiceRequests\Pages\ListServiceRequests;
use App\Filament\Shop\Resources\ServiceRequests\Pages\ViewServiceRequest;
use App\Filament\Shop\Resources\ServiceRequests\ServiceRequestResource;
use App\Livewire\Shop\ServiceRequestMessagesThread;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/** @return array{0: Shop, 1: User, 2: Location, 3: ServiceOffer} */
function makePublishedServiceOffer(string $nip = '5260250274', string $name = 'Aqua Serwis'): array
{
    $owner = User::factory()->shop()->create();
    $shop = app(OpenShop::class)->handle($owner, $name, $nip, profileType: ShopProfile::ServiceProvider);
    $location = app(SaveLocation::class)->handle($owner, $shop, new LocationData('Baza', 'Morska 10', 'Poznań'));
    $shop->refresh();

    $category = ServiceCategory::query()->where('active', true)->orderBy('id')->firstOrFail();

    $offer = app(SaveServiceOffer::class)->handle($owner, $shop, new ServiceOfferData(
        locationId: $location->id,
        categoryId: $category->id,
        title: 'Serwis i czyszczenie akwarium 200 l',
        description: 'Kompleksowe czyszczenie szyb, podłoża, filtra oraz podmiana wody.',
        priceFromGrosze: 25000,
        priceToGrosze: 40000,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Both,
        serviceRadiusKm: 30,
        travelFeeGrosze: 0,
        leadTimeLabel: '2-3 dni robocze',
    ));

    $published = app(PublishServiceOffer::class)->handle($owner, $offer);

    return [$shop, $owner, $location, $published];
}

function validServiceFormToken(int $secondsAgo = 10): string
{
    return Crypt::encryptString((string) now()->subSeconds($secondsAgo)->timestamp);
}

afterEach(function (): void {
    Carbon::setTestNow();
});

it('przyjmuje zgłoszenie usługi od gościa (e-mail lub telefon + zgoda) oraz zalogowanego klienta i blokuje własną firmę', function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 10:00:00');

    [$shop, $owner, $location, $offer] = makePublishedServiceOffer();
    $category = ServiceCategory::query()->where('active', true)->orderBy('id')->firstOrFail();
    $draftOffer = app(SaveServiceOffer::class)->handle($owner, $shop, new ServiceOfferData(
        locationId: $location->id,
        categoryId: $category->id,
        title: 'Szkic niedostępny publicznie',
        description: 'Opis szkicu usługi, który nie został jeszcze opublikowany.',
        priceFromGrosze: 15000,
        priceToGrosze: null,
        priceUnit: ServicePriceUnit::Service,
        serviceMode: ServiceMode::Stationary,
    ));

    $this->get(route('services.request.create', $draftOffer->id))->assertNotFound();
    $this->get(route('services.request.create', $offer->id))
        ->assertOk()
        ->assertSee('Zamów usługę')
        ->assertSee($offer->title);

    // Gość bez zgody i bez kontaktu dostaje błąd walidacji.
    $this->post(route('services.request.store', $offer->id), [
        'form_token' => validServiceFormToken(),
        'contact_name' => 'Jan Kowalski',
        'city' => 'Poznań',
    ])->assertSessionHasErrors(['data_consent']);

    $this->post(route('services.request.store', $offer->id), [
        'form_token' => validServiceFormToken(),
        'contact_name' => 'Jan Kowalski',
        'city' => 'Poznań',
        'data_consent' => '1',
    ])->assertSessionHasErrors(['contact_email']);

    // Gość z e-mailem i zgodą.
    $this->post(route('services.request.store', $offer->id), [
        'form_token' => validServiceFormToken(),
        'contact_name' => 'Anna Nowak',
        'contact_email' => 'anna.nowak@example.test',
        'city' => 'Poznań',
        'tank_volume_l' => 240,
        'description' => 'Zbiornik roślinny wymaga czyszczenia filtra.',
        'data_consent' => '1',
    ])->assertRedirect(route('services.request.sent'));

    $guestRequest = ServiceRequest::with('contact')->latest('id')->firstOrFail();
    expect($guestRequest->public_id)->toStartWith('srv_');
    expect($guestRequest->user_id)->toBeNull();
    expect($guestRequest->state)->toBe(ServiceRequestState::New);
    expect($guestRequest->service_title)->toBe($offer->title);
    expect($guestRequest->price_from_grosze)->toBe(25000);
    expect($guestRequest->consent_accepted_at)->not->toBeNull();
    expect($guestRequest->contact?->name)->toBe('Anna Nowak');
    expect($guestRequest->contact?->email)->toBe('anna.nowak@example.test');

    // Firma dostaje powiadomienie BEZ danych osobowych klienta.
    Notification::assertSentTo($owner, ServiceRequestNotice::class, function (ServiceRequestNotice $notice) use ($owner): bool {
        $mail = $notice->toMail($owner);
        $text = $mail->subject.' '.implode(' ', $mail->introLines);

        return $notice->kind === 'submitted'
            && $notice->recipientSide === 'shop'
            && ! str_contains($text, 'Anna Nowak')
            && ! str_contains($text, 'anna.nowak@example.test')
            && ! str_contains($text, 'Zbiornik roślinny');
    });

    // Gość dostaje potwierdzenie na e-mail.
    Notification::assertSentOnDemand(ServiceRequestNotice::class, function (ServiceRequestNotice $notice, array $channels, AnonymousNotifiable $notifiable): bool {
        return $notice->kind === 'submitted_confirmation'
            && $notice->recipientSide === 'guest'
            && $channels === ['mail']
            && $notifiable->routes['mail'] === 'anna.nowak@example.test';
    });

    // Gość z samym telefonem (bez e-maila) też przechodzi.
    $this->post(route('services.request.store', $offer->id), [
        'form_token' => validServiceFormToken(),
        'contact_name' => 'Piotr Zieliński',
        'contact_phone' => '+48 600 111 222',
        'city' => 'Swarzędz',
        'data_consent' => '1',
    ])->assertRedirect(route('services.request.sent'));

    expect(ServiceRequest::count())->toBe(2);

    // Wyłączenie zgłoszeń gości przez SettingKey blokuje gości.
    shopSetting(SettingKey::ServiceRequests, [
        ...SettingKey::ServiceRequests->default(),
        'guest_enabled' => false,
    ]);
    $this->post(route('services.request.store', $offer->id), [
        'form_token' => validServiceFormToken(),
        'contact_name' => 'Gość Zablokowany',
        'contact_email' => 'blocked@example.test',
        'city' => 'Poznań',
        'data_consent' => '1',
    ])->assertSessionHasErrors(['form']);

    // Zalogowany klient może zgłosić usługę i trafia do strefy klienta (z innego IP niż powyższe 5 prób gości).
    $customer = aquarist();
    $response = $this->actingAs($customer)
        ->withServerVariables(['REMOTE_ADDR' => '10.20.0.2'])
        ->post(route('services.request.store', $offer->id), [
            'form_token' => validServiceFormToken(),
            'contact_name' => $customer->name,
            'contact_email' => $customer->email,
            'contact_phone' => '601202303',
            'city' => 'Poznań',
            'description' => 'Proszę o termin w piątek.',
        ]);

    $customerRequest = ServiceRequest::where('user_id', $customer->id)->firstOrFail();
    $response->assertRedirect(route('account.service-requests.show', $customerRequest->id));

    // Właściciel / członek firmy nie może zgłosić własnej usługi.
    expect(fn () => app(SubmitServiceRequest::class)->handle($owner, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: $owner->name,
        contactEmail: $owner->email,
        contactPhone: '600000000',
        city: 'Poznań',
    )))->toThrow(AuthorizationException::class);
});

it('egzekwuje ochronę przed spamem: honeypot, timer formularza, throttle po IP i limity dzienne z ustawień', function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 10:00:00');

    shopSetting(SettingKey::ServiceRequests, [
        ...SettingKey::ServiceRequests->default(),
        'rate_per_ip_max' => 3,
        'rate_per_ip_window_seconds' => 3600,
        'daily_per_user' => 1,
        'daily_per_email' => 1,
        'form_timer_min_seconds' => 5,
        'form_timer_max_seconds' => 600,
    ]);

    [, , , $offer] = makePublishedServiceOffer();

    // 1) Honeypot fax odrzuca zgłoszenie bez zapisu.
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->post(route('services.request.store', $offer->id), [
            'form_token' => validServiceFormToken(20),
            'fax' => 'jestem botem',
            'contact_name' => 'Bot',
            'contact_email' => 'bot@example.test',
            'city' => 'Poznań',
            'data_consent' => '1',
        ])->assertSessionHasErrors(['form']);

    // 2) Zbyt szybkie wysłanie (< 5 s).
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->post(route('services.request.store', $offer->id), [
            'form_token' => validServiceFormToken(1),
            'contact_name' => 'Za Szybko',
            'contact_email' => 'fast@example.test',
            'city' => 'Poznań',
            'data_consent' => '1',
        ])->assertSessionHasErrors(['form']);

    // 3) Wygasły token (> 600 s).
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->post(route('services.request.store', $offer->id), [
            'form_token' => validServiceFormToken(700),
            'contact_name' => 'Wygasły',
            'contact_email' => 'old@example.test',
            'city' => 'Poznań',
            'data_consent' => '1',
        ])->assertSessionHasErrors(['form']);

    expect(ServiceRequest::count())->toBe(0);

    // 4) Czwarta próba z tego samego IP przekracza rate_per_ip_max=3 -> 429 z Retry-After.
    $this->withServerVariables(['REMOTE_ADDR' => '10.10.0.1'])
        ->post(route('services.request.store', $offer->id), [
            'form_token' => validServiceFormToken(20),
            'contact_name' => 'Czwarty',
            'contact_email' => 'fourth@example.test',
            'city' => 'Poznań',
            'data_consent' => '1',
        ])
        ->assertStatus(429)
        ->assertHeader('Retry-After');

    // 5) Limit dzienny per użytkownik i per e-mail (ustawiony na 1).
    $customer = aquarist();
    $submit = app(SubmitServiceRequest::class);
    $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: null,
        city: 'Poznań',
    ));

    expect(fn () => $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: null,
        city: 'Poznań',
    )))->toThrow(ValidationException::class);

    $submit->handle(null, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: 'Gość Pierwszy',
        contactEmail: 'limit-guest@example.test',
        contactPhone: null,
        city: 'Poznań',
        dataConsent: true,
    ));

    expect(fn () => $submit->handle(null, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: 'Gość Drugi',
        contactEmail: 'LIMIT-GUEST@example.test',
        contactPhone: null,
        city: 'Poznań',
        dataConsent: true,
    )))->toThrow(ValidationException::class);
});

it('egzekwuje automat stanów zgłoszenia, uprawnienia Policy i obsługę w panelu sklepu', function (): void {
    Notification::fake();

    [$shopA, $ownerA, , $offerA] = makePublishedServiceOffer('5260250274', 'Serwis A');
    $staffA = staffOf($shopA, $ownerA);
    [, $ownerB] = makePublishedServiceOffer('7740001454', 'Serwis B');
    [$productOnlyShop, $productOnlyOwner] = openShop('5252344078', 'Tylko Produkty');

    $customer = aquarist();
    $otherCustomer = aquarist();

    $submit = app(SubmitServiceRequest::class);
    $decide = app(DecideServiceRequest::class);
    $complete = app(CompleteServiceRequest::class);
    $cancel = app(CancelServiceRequest::class);

    // Ścieżka: new -> accepted -> completed.
    $req1 = $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offerA->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: '600500400',
        city: 'Poznań',
    ));

    // Obcy sklep i obcy klient nie mogą decydować ani anulować.
    expect(fn () => $decide->handle($ownerB, $req1, true))->toThrow(AuthorizationException::class);
    expect(fn () => $complete->handle($ownerA, $req1))->toThrow(AuthorizationException::class);
    expect(fn () => $cancel->handle($otherCustomer, $req1, 'Obcy'))->toThrow(AuthorizationException::class);

    $req1 = $decide->handle($staffA, $req1, true);
    expect($req1->state)->toBe(ServiceRequestState::Accepted);
    expect($req1->decided_at)->not->toBeNull();
    expect($req1->finished_at)->toBeNull();

    // Ponowna decyzja na przyjętym zgłoszeniu jest zablokowana przez Policy.
    expect(fn () => $decide->handle($ownerA, $req1, false, 'Za późno'))->toThrow(AuthorizationException::class);

    $req1 = $complete->handle($ownerA, $req1, 'Zrobione zgodnie z ustaleniami');
    expect($req1->state)->toBe(ServiceRequestState::Completed);
    expect($req1->finished_at)->not->toBeNull();
    expect($req1->pseudonymize_at)->not->toBeNull();
    expect($req1->events()->count())->toBe(3);

    // Stan końcowy blokuje anulowanie.
    expect(fn () => $cancel->handle($customer, $req1))->toThrow(AuthorizationException::class);

    Notification::assertSentTo($customer, ServiceRequestNotice::class, fn (ServiceRequestNotice $n): bool => $n->kind === 'accepted');
    Notification::assertSentTo($customer, ServiceRequestNotice::class, fn (ServiceRequestNotice $n): bool => $n->kind === 'completed');

    // Ścieżka: new -> rejected (powód obowiązkowy, powiadomienie do gościa).
    $guestReq = $submit->handle(null, new SubmitServiceRequestData(
        serviceOfferId: $offerA->id,
        contactName: 'Gość Odrzucony',
        contactEmail: 'guest-rejected@example.test',
        contactPhone: null,
        city: 'Poznań',
        dataConsent: true,
    ));

    expect(fn () => $decide->handle($ownerA, $guestReq, false, ''))->toThrow(ValidationException::class);
    $guestReq = $decide->handle($ownerA, $guestReq, false, 'Brak wolnych terminów w tym tygodniu');
    expect($guestReq->state)->toBe(ServiceRequestState::Rejected);
    expect($guestReq->rejection_reason)->toBe('Brak wolnych terminów w tym tygodniu');

    Notification::assertSentOnDemand(ServiceRequestNotice::class, fn (ServiceRequestNotice $n): bool => $n->kind === 'rejected' && $n->recipientSide === 'guest');

    // Ścieżka: anulowanie przez klienta przez HTTP w strefie klienta.
    $reqCancel = $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offerA->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: null,
        city: 'Poznań',
    ));

    $this->actingAs($customer)
        ->post(route('account.service-requests.cancel', $reqCancel->id))
        ->assertRedirect(route('account.service-requests.show', $reqCancel->id));

    expect($reqCancel->refresh()->state)->toBe(ServiceRequestState::Cancelled);

    // Panel sklepu: profil czysto produktowy nie widzi zasobu zgłoszeń usług.
    inShopPanel($productOnlyShop, $productOnlyOwner);
    expect(ServiceRequestResource::canViewAny())->toBeFalse();

    // Panel sklepu usługodawcy widzi listę, badge i szczegóły.
    $openReq = $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offerA->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: null,
        city: 'Poznań',
    ));

    inShopPanel($shopA, $ownerA);
    expect(ServiceRequestResource::canViewAny())->toBeTrue();
    expect(ServiceRequestResource::canView($openReq))->toBeTrue();
    expect(ServiceRequestResource::getNavigationBadge())->toBe('1');

    Livewire::test(ListServiceRequests::class)
        ->assertSuccessful()
        ->assertSee($openReq->public_id);

    Livewire::test(ViewServiceRequest::class, ['record' => $openReq->getRouteKey()])
        ->assertSuccessful()
        ->assertSee($openReq->public_id)
        ->assertSee($openReq->service_title);
});

it('obsługuje wątek wiadomości klient-firma, powiadomienia e-mail i push z throttlingiem, uciekanie HTML i liczniki', function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 10:00:00');

    shopSetting(SettingKey::ServiceRequests, [
        ...SettingKey::ServiceRequests->default(),
        'messages_after_finish_days' => 7,
        'message_max_length' => 80,
        'message_rate_limit_max' => 3,
        'message_rate_limit_window_minutes' => 30,
        'message_notify_throttle_minutes' => 15,
    ]);
    shopSetting(SettingKey::PushNotifications, [
        'enabled' => true,
        'reminder_hour' => 8,
        'low_stock_default' => false,
    ]);

    [$shop, $owner, , $offer] = makePublishedServiceOffer();
    $customer = aquarist();
    $otherCustomer = aquarist();

    $submit = app(SubmitServiceRequest::class);
    $send = app(SendServiceRequestMessage::class);

    // Zgłoszenie gościa nie ma wątku wiadomości.
    $guestReq = $submit->handle(null, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: 'Gość Bez Czatu',
        contactEmail: 'guest@example.test',
        contactPhone: null,
        city: 'Poznań',
        dataConsent: true,
    ));
    expect(fn () => $send->handle($owner, $guestReq, new ServiceRequestMessageData('Próba czatu z gościem')))
        ->toThrow(AuthorizationException::class);

    // Zgłoszenie zalogowanego klienta.
    $req = $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: '600700800',
        city: 'Poznań',
    ));

    // Konfiguracja preferencji klienta: wyłączony e-mail, włączony push dla Topic::ServiceRequests.
    PushSubscription::create([
        'user_id' => $customer->id,
        'endpoint' => 'https://push.example.test/srv-sub-1',
        'endpoint_hash' => PushSubscription::hashEndpoint('https://push.example.test/srv-sub-1'),
        'p256dh' => 'key-p256dh',
        'auth_token' => 'key-auth',
        'content_encoding' => 'aes128gcm',
    ]);

    $this->actingAs($customer)
        ->post(route('account.service-requests-preferences'), [
            'service_requests_email' => '0',
            'service_requests_push' => '1',
        ])
        ->assertRedirect(route('account'));

    expect(app(Preferences::class)->allowsEmail($customer->id, Topic::ServiceRequests))->toBeFalse();
    expect(app(Preferences::class)->allowsPush($customer->id, Topic::ServiceRequests))->toBeTrue();

    // Limit długości wiadomości.
    expect(fn () => $send->handle($customer, $req, new ServiceRequestMessageData(str_repeat('x', 81))))
        ->toThrow(ValidationException::class);

    // Obcy klient dostaje 404.
    $this->actingAs($otherCustomer)
        ->post(route('account.service-requests.messages.store', $req->id), ['body' => 'Obcy'])
        ->assertNotFound();

    // Klient wysyła wiadomość z HTML i linkiem -> firma dostaje powiadomienie bez treści.
    $secretMsg = '<script>alert(1)</script> Zobacz https://example.test/info';
    $send->handle($customer, $req, new ServiceRequestMessageData($secretMsg));

    Notification::assertSentTo($owner, ServiceRequestNotice::class, function (ServiceRequestNotice $notice, array $channels) use ($owner, $secretMsg): bool {
        if ($notice->kind !== 'message') {
            return false;
        }
        $mail = $notice->toMail($owner);

        return $channels === ['mail']
            && ! str_contains((string) $mail->subject, $secretMsg)
            && ! str_contains(implode(' ', $mail->introLines), $secretMsg);
    });

    // Druga wiadomość klienta po 5 minutach jest wstrzymana przez throttling (15 min).
    Carbon::setTestNow('2026-12-10 10:05:00');
    $send->handle($customer, $req, new ServiceRequestMessageData('Dopisuję szczegół'));
    $shopMsgNotifications = Notification::sent($owner, ServiceRequestNotice::class, fn (ServiceRequestNotice $n): bool => $n->kind === 'message');
    expect($shopMsgNotifications)->toHaveCount(1);

    // Po 15 minutach trzecia wiadomość wysyła kolejne powiadomienie.
    Carbon::setTestNow('2026-12-10 10:15:00');
    $send->handle($customer, $req, new ServiceRequestMessageData('Po 15 minutach'));
    $shopMsgNotificationsAfter = Notification::sent($owner, ServiceRequestNotice::class, fn (ServiceRequestNotice $n): bool => $n->kind === 'message');
    expect($shopMsgNotificationsAfter)->toHaveCount(2);

    // Czwarta wiadomość w oknie 30 min przekracza limit wysyłki (3).
    expect(fn () => $send->handle($customer, $req, new ServiceRequestMessageData('Za dużo naraz')))
        ->toThrow(ValidationException::class);

    expect(app(ServiceRequestMessages::class)->unreadCountForShop($shop->id))->toBe(3);

    // Otwarcie wątku w panelu sklepu oznacza wiadomości jako przeczytane, ucieka HTML i wysyła odpowiedź (push do klienta).
    inShopPanel($shop, $owner);
    Livewire::test(ServiceRequestMessagesThread::class, ['record' => $req])
        ->assertSee('Zobacz https://example.test/info')
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertDontSee('<a href="https://example.test/info"', false)
        ->assertSeeHtml('aria-live="polite"')
        ->set('body', '<b>Potwierdzam</b> zobacz https://firma.test/cennik')
        ->call('send')
        ->assertHasNoErrors()
        ->assertSee('Wiadomość została wysłana.');

    expect(app(ServiceRequestMessages::class)->unreadCountForShop($shop->id))->toBe(0);
    expect(app(ServiceRequestMessages::class)->unreadCountForCustomer($customer->id))->toBe(1);

    Notification::assertSentTo($customer, ServiceRequestNotice::class, function (ServiceRequestNotice $notice, array $channels) use ($customer): bool {
        if ($notice->kind !== 'message') {
            return false;
        }
        $payload = $notice->toWebPush($customer);

        return $channels === [WebPushChannel::class]
            && $payload !== null
            && str_contains($payload->url, '/moje-konto/uslugi/');
    });

    // Strefa klienta pokazuje licznik, escape-uje HTML i zeruje nieprzeczytane przy otwarciu.
    $this->actingAs($customer)
        ->get(route('account.service-requests.index'))
        ->assertOk()
        ->assertSee('Nieprzeczytane wiadomości: 1')
        ->assertSee('1 nowe');

    $this->actingAs($customer)
        ->get(route('account.service-requests.show', $req->id))
        ->assertOk()
        ->assertSee('zobacz https://firma.test/cennik')
        ->assertDontSee('<b>Potwierdzam</b>', false)
        ->assertDontSee('<a href="https://firma.test/cennik"', false);

    expect(app(ServiceRequestMessages::class)->unreadCountForCustomer($customer->id))->toBe(0);
    expect(app(MarkServiceRequestMessagesRead::class)->handle($customer, $req, ServiceRequestMessageAuthor::Customer))->toBe(0);

    // Zakończenie zgłoszenia i upływ okna wiadomości (7 dni).
    app(DecideServiceRequest::class)->handle($owner, $req, true);
    $req = app(CompleteServiceRequest::class)->handle($owner, $req);

    // Gdy oba kanały wyłączone, brak kolejnych powiadomień.
    app(SaveNotificationPreference::class)->handle($customer, Topic::ServiceRequests, email: false, push: false);

    Carbon::setTestNow('2026-12-17 10:14:00');
    $send->handle($owner, $req, new ServiceRequestMessageData('Ostatnia wiadomość w oknie'));

    Carbon::setTestNow('2026-12-17 10:16:00');
    expect(fn () => $send->handle($customer, $req, new ServiceRequestMessageData('Po oknie')))
        ->toThrow(AuthorizationException::class);
    expect(fn () => $send->handle($owner, $req, new ServiceRequestMessageData('Firma po oknie')))
        ->toThrow(AuthorizationException::class);
});

it('obejmuje zgłoszenia i wiadomości w eksporcie oraz usunięciu konta i pseudonimizuje dane po okresie z ustawień', function (): void {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 12:00:00');

    [, $owner, , $offer] = makePublishedServiceOffer();
    $customer = aquarist();
    $submit = app(SubmitServiceRequest::class);
    $send = app(SendServiceRequestMessage::class);

    // 1) Zgłoszenie gościa (otwarte) i zgłoszenie zakończone klienta.
    $guestReq = $submit->handle(null, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: 'Gość RODO',
        contactEmail: 'rodo-guest@example.test',
        contactPhone: '500600700',
        city: 'Poznań',
        contactAddress: 'Kwiatowa 5',
        description: 'Prywatny opis gościa',
        dataConsent: true,
    ));

    $customerReq = $submit->handle($customer, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: $customer->name,
        contactEmail: $customer->email,
        contactPhone: '600700800',
        city: 'Poznań',
        description: 'Prywatny opis klienta',
    ));
    $customerMsg = $send->handle($customer, $customerReq, new ServiceRequestMessageData('Kod do domofonu 1234'));
    $shopMsg = $send->handle($owner, $customerReq, new ServiceRequestMessageData('Dziękuję, zapisane'));

    // Eksport danych konta zawiera zgłoszenia i wiadomości.
    $export = app(ExportAccount::class)->handle($customer);
    expect($export['service_requests'])->toHaveCount(1);
    expect($export['service_requests'][0]['public_id'])->toBe($customerReq->public_id);
    expect($export['service_requests'][0]['description'])->toBe('Prywatny opis klienta');
    expect($export['service_requests'][0]['contact']['phone'])->toBe('600700800');
    expect($export['service_requests'][0]['messages'])->toHaveCount(2);
    expect($export['service_request_messages'])->toHaveCount(1);
    expect($export['service_request_messages'][0]['body'])->toBe('Kod do domofonu 1234');

    // Zamykamy zgłoszenie klienta (ustawia pseudonymize_at = +90 dni).
    app(DecideServiceRequest::class)->handle($owner, $customerReq, false, 'Prywatny powód odrzucenia');

    // Przed upływem 90 dni nic nie jest pseudonimizowane.
    Carbon::setTestNow('2027-03-09 12:00:00');
    expect(app(PseudonymizeServiceRequests::class)->handle())->toBe(0);
    expect($guestReq->refresh()->contactVisible())->toBeTrue();

    // Po 90 dniach kontakt staje się niewidoczny od razu przy odczycie, a harmonogram czyści bazę.
    Carbon::setTestNow('2027-03-11 12:00:00');
    expect($guestReq->refresh()->contactVisible())->toBeFalse();
    expect($customerReq->refresh()->contactVisible())->toBeFalse();

    $processed = app(PseudonymizeServiceRequests::class)->handle();
    expect($processed)->toBe(2);

    $guestReq->refresh();
    $customerReq->refresh();
    $customerMsg->refresh();
    $shopMsg->refresh();

    expect($guestReq->contact()->exists())->toBeFalse();
    expect($guestReq->description)->toBeNull();
    expect($guestReq->email_hash)->toBeNull();
    expect($guestReq->pseudonymized_at)->not->toBeNull();

    expect($customerReq->user_id)->toBeNull();
    expect($customerReq->contact()->exists())->toBeFalse();
    expect($customerReq->description)->toBeNull();
    expect($customerReq->rejection_reason)->toBeNull();
    expect($customerReq->pseudonymized_at)->not->toBeNull();

    expect($customerMsg->body)->toBeNull();
    expect($customerMsg->author_id)->toBeNull();
    expect($customerMsg->pseudonymized_at)->not->toBeNull();
    expect($shopMsg->body)->toBeNull();
    expect($shopMsg->author_id)->toBeNull();
    expect($shopMsg->pseudonymized_at)->not->toBeNull();

    // 2) Usunięcie konta klienta od razu pseudonimizuje jego otwarte zgłoszenie i wiadomości.
    Carbon::setTestNow('2026-12-10 12:00:00');
    $secondCustomer = aquarist();
    $openReq = $submit->handle($secondCustomer, new SubmitServiceRequestData(
        serviceOfferId: $offer->id,
        contactName: $secondCustomer->name,
        contactEmail: $secondCustomer->email,
        contactPhone: '555444333',
        city: 'Poznań',
        description: 'Opis do usunięcia',
    ));
    $openMsg = $send->handle($secondCustomer, $openReq, new ServiceRequestMessageData('Wiadomość przed usunięciem konta'));

    $deleted = app(DeleteAccount::class)->handle($secondCustomer, 'password');
    expect($deleted)->toBeTrue();

    $openReq->refresh();
    $openMsg->refresh();
    expect($openReq->user_id)->toBeNull();
    expect($openReq->contact()->exists())->toBeFalse();
    expect($openReq->description)->toBeNull();
    expect($openReq->pseudonymized_at)->not->toBeNull();
    expect(ServiceRequestMessage::find($openMsg->id)?->body)->toBeNull();
    expect(ServiceRequestMessage::find($openMsg->id)?->pseudonymized_at)->not->toBeNull();
});
