<?php

use App\Domain\Aquarium\Actions\CreateTank;
use App\Domain\Aquarium\Data\TankData;
use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function sec2Token(User $user): string
{
    return app(IssueMobileToken::class)->handle(new IssueMobileTokenData($user, 'Telefon'))->plainTextToken;
}

it('keys guest rate limit by IP only and applies stricter limit on expensive routes', function (): void {
    shopSetting(SettingKey::MobileApi, [
        ...SettingKey::MobileApi->default(),
        'requests_per_minute' => 10,
        'guest_expensive_per_minute' => 3,
    ]);

    // Losowe installation_id nie omija limitu: i tak liczy się IP.
    for ($i = 0; $i < 3; $i++) {
        $this->getJson('/api/v1/catalog/search?q=neon&installation_id=rnd-'.$i)->assertOk();
    }
    $this->getJson('/api/v1/catalog/search?q=neon&installation_id=rnd-x')
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Trasa nie-kosztowna ma zwykły limit, a losowe installation_id nadal nie daje nowego budżetu.
    $statuses = [];
    for ($i = 0; $i < 11; $i++) {
        $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '10.9.0.2'])
            ->getJson('/api/v1/kb/bundle?installation_id=rnd-'.$i)->getStatusCode();
    }
    expect($statuses[10])->toBe(429)->and($statuses[0])->not->toBe(429);
});

it('validates catalog search q and city length', function (): void {
    $this->getJson('/api/v1/catalog/search?q='.str_repeat('a', 81))->assertUnprocessable();
    $this->getJson('/api/v1/catalog/search?q=neon&city='.str_repeat('a', 61))->assertUnprocessable();
    $this->getJson('/api/v1/catalog/search?q='.str_repeat('a', 80))->assertOk();
});

it('rejects too many or non-scalar stocking items', function (): void {
    $this->postJson('/api/v1/calculators/stocking', [
        'volume' => 100,
        'items' => array_fill(0, 31, ['species' => 'FN0011', 'quantity' => 1, 'length' => 4]),
    ])->assertUnprocessable();

    $this->postJson('/api/v1/calculators/stocking', [
        'volume' => 100,
        'items' => [['species' => ['x'], 'quantity' => 1, 'length' => 4]],
    ])->assertUnprocessable();

    $this->postJson('/api/v1/calculators/stocking', ['volume' => 100, 'items' => ['tekst']])->assertUnprocessable();
});

it('validates supply dates and rejects reused idempotency key with different data', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    Carbon::setTestNow('2026-12-10 12:00:00');

    $user = aquarist();
    $token = sec2Token($user);
    $tank = app(CreateTank::class)->handle($user, new TankData(
        name: 'Salon', type: 'Ogólne / Towarzyskie', sizeBand: '', volumeLiters: 100, hasVolumeLiters: true,
    ));
    $supply = TankSupply::create([
        'tank_id' => $tank->id, 'catalog_id' => 'CH0048', 'unit' => SupplyUnit::Ml,
        'package_amount' => '250', 'remaining_amount' => '250', 'balance_at' => now(),
        'dose_amount' => '5', 'dose_per_liters' => '200', 'interval_days' => 7,
    ]);

    $this->withToken($token)->postJson('/api/v1/supplies', ['tank_id' => $tank->id, 'catalog_id' => 'CH0048', 'unit' => 'ml', 'package_amount' => 250, 'opened_at' => '1990-01-01'])
        ->assertUnprocessable();
    $this->withToken($token)->patchJson("/api/v1/supplies/{$supply->id}", ['opened_at' => '2030-01-01'])
        ->assertUnprocessable();
    $this->withToken($token)->postJson("/api/v1/supplies/{$supply->id}/events", ['kind' => 'use', 'idempotency_key' => 'k-dates', 'occurred_at' => '2031-01-01T00:00:00Z'])
        ->assertUnprocessable();

    $payload = ['kind' => 'use', 'idempotency_key' => 'k-1', 'occurred_at' => '2026-12-09T09:00:00Z'];
    $this->withToken($token)->postJson("/api/v1/supplies/{$supply->id}/events", $payload)->assertCreated();
    $this->withToken($token)->postJson("/api/v1/supplies/{$supply->id}/events", $payload)->assertOk();
    $this->withToken($token)->postJson("/api/v1/supplies/{$supply->id}/events", [...$payload, 'kind' => 'restock'])
        ->assertStatus(409)->assertJsonPath('error.code', 'idempotency_conflict');
    $this->withToken($token)->postJson("/api/v1/supplies/{$supply->id}/events", [...$payload, 'occurred_at' => '2026-12-09T10:00:00Z'])
        ->assertStatus(409);
});

it('serves expiring unsubscribe link with GET confirmation and POST action', function (): void {
    Carbon::setTestNow('2026-12-10 12:00:00');
    $user = aquarist();
    $url = NotificationLinks::unsubscribeUrl($user->id, Topic::CityShops);

    expect($url)->toContain('expires=');

    $this->get($url)->assertOk()->assertSee('Wypisz mnie')->assertDontSee('Wyłączono powiadomienia');
    $this->post($url)->assertOk()->assertSee('Wyłączono powiadomienia e-mail dla kategorii');

    Carbon::setTestNow('2027-03-01 12:00:00');
    $this->get($url)->assertForbidden();
});

it('rejects overlong ids in advisor check', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    $token = sec2Token(aquarist());

    $this->withToken($token)->postJson('/api/v1/advisor/check', ['species' => [str_repeat('A', 65), 'FN0011']])
        ->assertUnprocessable();
    $this->withToken($token)->postJson('/api/v1/advisor/check', ['species' => [['id' => 'FN0011', 'quantity' => 999999], 'FN0090']])
        ->assertOk();
});
