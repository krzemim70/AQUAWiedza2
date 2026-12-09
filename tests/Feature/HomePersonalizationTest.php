<?php

use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Privacy\Contracts\ConsentState;
use App\Domain\Privacy\Data\ConsentChoice;
use App\Domain\Settings\SettingKey;

it('records recent views only after consent and keeps the configured limit', function () {
    app(ImportPackage::class)->handle(base_path('tests/Fixtures/KnowledgeBase'));
    shopSetting(SettingKey::ListingConfig, ['per_page' => 24, 'shop_per_page' => 12, 'similar_limit' => 4, 'complementary_limit' => 4, 'recent_views_limit' => 1]);

    $this->get('/katalog/fauna/FN0001')->assertOk()->assertCookieMissing(ConsentState::RECENT_COOKIE);

    $consent = (new ConsentChoice(app(ConsentState::class)->currentVersion(), true, false))->toCookieValue();
    $response = $this->withCookie(ConsentState::COOKIE_NAME, $consent)
        ->withCookie(ConsentState::RECENT_COOKIE, json_encode(['flora:FL0001']))
        ->get('/katalog/fauna/FN0001')->assertOk();
    expect(json_decode($response->getCookie(ConsentState::RECENT_COOKIE)->getValue(), true))->toBe(['fauna:FN0001']);
});

it('shows the navigation and trust information on the home page', function () {
    $this->get('/')->assertOk()->assertSee('Promocje')->assertSee('Białej liście VAT')->assertDontSee('Ostatnio oglądane');
});
