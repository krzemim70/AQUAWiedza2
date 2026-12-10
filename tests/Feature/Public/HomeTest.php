<?php

use App\Domain\Advisor\Engine\TankBand;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankType;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Models\Tier;
use App\Models\User;

it('serves the home page with a single heading and guest advisor link', function () {
    $response = $this->get('/')->assertOk()
        ->assertSee('Dobierz do mojego akwarium')
        ->assertSee('href="'.route('drop.show').'"', false)
        ->assertDontSee('Jak to działa')
        ->assertDontSee('Cztery obszary doradcy');

    expect(substr_count($response->getContent(), '<h1'))->toBe(1);
});

it('links to guest selection when a user has no tank', function () {
    $this->actingAs(User::factory()->create())->get('/')->assertOk()
        ->assertSee('href="'.route('drop.show').'"', false);
});

it('links to the tank advisor when a user has a tank', function () {
    $user = User::factory()->create();
    Tank::create(['user_id' => $user->id, 'name' => 'Akwarium', 'type' => TankType::Planted->value, 'size_band' => TankBand::Small]);
    $this->actingAs($user)->get('/')->assertOk()
        ->assertSee('href="'.route('advisor.tank').'"', false);
});

it('serves placeholder content pages', function (string $url) {
    $this->get($url)->assertOk()->assertSee('w przygotowaniu');
})->with(['/regulamin', '/prywatnosc', '/kontakt', '/dla-sklepow']);

it('serves the guest quick selection under /dobor', function () {
    $this->get('/dobor')->assertOk()->assertSee('Wielkość akwarium')->assertSee('Wielkość ryby (opcjonalnie)');
});

it('renders plans, shop information and FAQ', function () {
    $this->get('/')->assertOk()->assertSee('Free')->assertSee('Pro')
        ->assertSee('Działy sklepu')->assertSee('Pytania i odpowiedzi')
        ->assertDontSee('Cztery obszary doradcy');
});

it('validates, rounds and clears the location in the session', function () {
    $this->get('/')->assertOk()->assertSee('Użyj mojej lokalizacji')->assertSee('Przejdź do Doradcy');
    $this->postJson('/okolica', ['lat' => 91, 'lng' => 20])->assertUnprocessable();
    $this->postJson('/okolica', ['lat' => 50.1234, 'lng' => 19.9876])->assertOk()
        ->assertSessionHas('home_location', [
            'source' => 'coords',
            'label' => 'Twoja lokalizacja',
            'city' => null,
            'lat' => 50.12,
            'lng' => 19.99,
            'radius' => 25,
        ]);
    $this->post('/okolica', ['clear' => 1])->assertRedirect(route('home'))->assertSessionMissing('home_location');
});

it('uses features from the access matrix in the plan comparison', function () {
    foreach ([Feature::TankView, Feature::TankRanking, Feature::MeasurementWrite, Feature::MeasurementHistory, Feature::Reminders, Feature::AssistantQuery, Feature::Redfield] as $feature) {
        expect($feature->minTier())->toBe(Tier::Tank);
    }
    foreach ([Feature::MeasurementTrends, Feature::ReminderSuggestions, Feature::Journal] as $feature) {
        expect($feature->minTier())->toBe(Tier::Fishroom);
    }
    expect(Feature::GuidedAdvisor->minTier())->toBe(Tier::Fishroom);
});
