<?php

use App\Domain\Aquarium\Models\Equipment;
use App\Domain\Aquarium\Models\Livestock;
use App\Domain\Aquarium\Models\Measurement;
use App\Domain\Aquarium\Models\MeasurementMethod;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function api4MobileToken(User $user, string $device = 'Telefon testowy'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

it('requires a valid mobile token on all tank and measurement endpoints', function (): void {
    $owner = aquarist();
    $tank = tankFor($owner);

    $this->getJson('/api/v1/tanks')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/tanks', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->patchJson("/api/v1/tanks/{$tank->id}", [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson("/api/v1/tanks/{$tank->id}")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}/measurements")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson("/api/v1/tanks/{$tank->id}/measurements", [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}/water-hints")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson("/api/v1/tanks/{$tank->id}/trends")->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

it('creates a tank in 3 fields, computes size band from volume and lists tanks with latest measurement summary', function (): void {
    Carbon::setTestNow('2026-12-09 10:00:00');
    $user = aquarist(fishroom: true);
    $token = api4MobileToken($user);

    // Szybkie dodanie w 3 polach: nazwa, typ, litraż -> pasmo wyliczone z litrów (120 l => medium).
    $created = $this->withToken($token)
        ->postJson('/api/v1/tanks', [
            'name' => 'Salon',
            'type' => 'Ogólne / Towarzyskie',
            'volume_liters' => 120,
        ])
        ->assertCreated()
        ->assertHeader('X-Request-Id')
        ->assertJsonPath('data.name', 'Salon')
        ->assertJsonPath('data.type', 'Ogólne / Towarzyskie')
        ->assertJsonPath('data.size_band', 'medium')
        ->assertJsonPath('data.latest_measurement', null);

    expect($created->json('data.volume_liters'))->toBe(120)
        ->and($created->json('data.created_at'))->toBe('2026-12-09T10:00:00Z');

    $tankId = (int) $created->json('data.id');

    // Bez litrów wymagane jest pasmo wielkości.
    $this->withToken($token)
        ->postJson('/api/v1/tanks', [
            'name' => 'Bez rozmiaru',
            'type' => 'Roślinne',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['code', 'message', 'request_id', 'details' => ['size_band']]]);

    // Bez litrów, ale z pasmem -> 201 i volume_liters = null.
    $this->withToken($token)
        ->postJson('/api/v1/tanks', [
            'name' => 'Krewetkarium',
            'type' => 'Nano / Krewetkarium',
            'size_band' => 'nano',
        ])
        ->assertCreated()
        ->assertJsonPath('data.volume_liters', null)
        ->assertJsonPath('data.size_band', 'nano');

    // Zapis pomiaru do pierwszego zbiornika pojawia się w skrócie na liście.
    measure($user, $tankId, ['ph' => '7.2', 'temp_c' => '24.5'], Carbon::parse('2026-12-09 09:30:00', 'UTC'));

    $list = $this->withToken($token)
        ->getJson('/api/v1/tanks')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $tankId)
        ->assertJsonPath('data.0.name', 'Salon')
        ->assertJsonPath('data.0.size_band', 'medium')
        ->assertJsonPath('data.0.latest_measurement.measured_at', '2026-12-09T09:30:00Z')
        ->assertJsonPath('data.1.latest_measurement', null);

    expect($list->json('data.0.volume_liters'))->toBe(120)
        ->and($list->json('data.0.latest_measurement.values.ph'))->toBe(7.2)
        ->and($list->json('data.0.latest_measurement.values.temp_c'))->toBe(24.5);
});

it('enforces tank limit for free accounts and allows multiple tanks for fishroom accounts', function (): void {
    $freeUser = aquarist(fishroom: false);
    $freeToken = api4MobileToken($freeUser);

    $this->withToken($freeToken)
        ->postJson('/api/v1/tanks', [
            'name' => 'Pierwszy',
            'type' => 'Ogólne / Towarzyskie',
            'volume_liters' => 60,
        ])
        ->assertCreated()
        ->assertJsonPath('data.size_band', 'small');

    $this->withToken($freeToken)
        ->postJson('/api/v1/tanks', [
            'name' => 'Drugi',
            'type' => 'Roślinne',
            'volume_liters' => 112,
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'tank_limit');

    expect(Tank::ownedBy($freeUser)->count())->toBe(1);

    $proUser = aquarist(fishroom: true);
    $proToken = api4MobileToken($proUser);

    $this->withToken($proToken)
        ->postJson('/api/v1/tanks', [
            'name' => 'Pro 1',
            'type' => 'Roślinne',
            'volume_liters' => 100,
        ])
        ->assertCreated();

    $this->withToken($proToken)
        ->postJson('/api/v1/tanks', [
            'name' => 'Pro 2',
            'type' => 'Nano / Krewetkarium',
            'volume_liters' => 30,
        ])
        ->assertCreated();

    expect(Tank::ownedBy($proUser)->count())->toBe(2);
});

it('shows tank details with read-only livestock and equipment, updates name and volume and deletes tank', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    $user = aquarist();
    $token = api4MobileToken($user);

    $created = $this->withToken($token)
        ->postJson('/api/v1/tanks', [
            'name' => 'Biuro',
            'type' => 'Ogólne / Towarzyskie',
            'volume_liters' => 80,
        ])
        ->assertCreated();

    $tankId = (int) $created->json('data.id');
    $equipmentEntry = app(Catalog::class)->snapshot(Area::Equipment)[0];

    Livestock::create([
        'tank_id' => $tankId,
        'area' => Area::Fauna,
        'catalog_id' => 'FN0029',
        'quantity' => 10,
    ]);
    Equipment::create([
        'tank_id' => $tankId,
        'area' => Area::Equipment,
        'catalog_id' => $equipmentEntry->id,
        'quantity' => 1,
    ]);

    $detail = $this->withToken($token)
        ->getJson("/api/v1/tanks/{$tankId}")
        ->assertOk()
        ->assertJsonPath('data.id', $tankId)
        ->assertJsonPath('data.size_band', 'small')
        ->assertJsonCount(1, 'data.livestock')
        ->assertJsonPath('data.livestock.0.area', 'fauna')
        ->assertJsonPath('data.livestock.0.catalog_id', 'FN0029')
        ->assertJsonPath('data.livestock.0.quantity', 10)
        ->assertJsonCount(1, 'data.equipment')
        ->assertJsonPath('data.equipment.0.area', 'equipment')
        ->assertJsonPath('data.equipment.0.catalog_id', $equipmentEntry->id)
        ->assertJsonPath('data.equipment.0.name', $equipmentEntry->name);

    expect($detail->json('data.livestock.0.name'))->not->toBeNull();

    // Zmiana nazwy i litrażu aktualizuje pasmo wielkości (300 l => large).
    $updated = $this->withToken($token)
        ->patchJson("/api/v1/tanks/{$tankId}", [
            'name' => 'Salon główny',
            'volume_liters' => 300,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Salon główny')
        ->assertJsonPath('data.size_band', 'large');

    expect($updated->json('data.volume_liters'))->toBe(300);

    // Zmiana samej nazwy zachowuje zapisany litraż i pasmo.
    $renamed = $this->withToken($token)
        ->patchJson("/api/v1/tanks/{$tankId}", [
            'name' => 'Salon 300',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Salon 300')
        ->assertJsonPath('data.size_band', 'large');

    expect($renamed->json('data.volume_liters'))->toBe(300);

    // Usunięcie zbiornika.
    $this->withToken($token)
        ->deleteJson("/api/v1/tanks/{$tankId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(Tank::find($tankId))->toBeNull();

    $this->withToken($token)
        ->getJson("/api/v1/tanks/{$tankId}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');
});

it('returns 404 resource_not_found for another users tank on every endpoint', function (): void {
    $owner = aquarist(fishroom: true);
    $otherTank = tankFor($owner, 'Cudzy zbiornik');

    $intruderFree = aquarist(fishroom: false);
    $intruderPro = aquarist(fishroom: true);

    foreach ([$intruderFree, $intruderPro] as $intruder) {
        $token = api4MobileToken($intruder);

        $this->withToken($token)
            ->getJson("/api/v1/tanks/{$otherTank->id}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($token)
            ->patchJson("/api/v1/tanks/{$otherTank->id}", ['name' => 'Przejęty'])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($token)
            ->deleteJson("/api/v1/tanks/{$otherTank->id}")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($token)
            ->postJson("/api/v1/tanks/{$otherTank->id}/measurements", ['ph' => 7.0])
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($token)
            ->getJson("/api/v1/tanks/{$otherTank->id}/measurements")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($token)
            ->getJson("/api/v1/tanks/{$otherTank->id}/water-hints")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');

        $this->withToken($token)
            ->getJson("/api/v1/tanks/{$otherTank->id}/trends?days=30")
            ->assertNotFound()
            ->assertJsonPath('error.code', 'resource_not_found');
    }

    expect(Tank::find($otherTank->id)?->name)->toBe('Cudzy zbiornik');
});

it('saves measurements idempotently with device timestamp and returns water hints with catalogue evidence', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    Carbon::setTestNow('2026-12-09 12:00:00');

    $user = aquarist();
    $tank = tankFor($user);
    Livestock::create(['tank_id' => $tank->id, 'area' => Area::Fauna, 'catalog_id' => 'FN0029', 'quantity' => 6]);
    $token = api4MobileToken($user);

    // Przed pierwszym pomiarem water-hints zwraca null.
    $this->withToken($token)
        ->getJson("/api/v1/tanks/{$tank->id}/water-hints")
        ->assertOk()
        ->assertJsonPath('data', null);

    // Pusty zestaw parametrów odrzucony przez walidację domeny.
    $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", [
            'measured_at' => '2026-12-09T11:30:00+01:00',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    $payload = [
        'idempotency_key' => 'offline-op-001',
        'measured_at' => '2026-12-09T11:30:00+01:00',
        'method' => MeasurementMethod::Drop->value,
        'values' => [
            'ph' => 7.9,
            'temp_c' => 24.5,
            'no3' => 15,
        ],
    ];

    $first = $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", $payload)
        ->assertCreated()
        ->assertJsonPath('data.measurement.idempotency_key', 'offline-op-001')
        ->assertJsonPath('data.measurement.measured_at', '2026-12-09T10:30:00Z')
        ->assertJsonPath('data.measurement.method', 'drop')
        ->assertJsonPath('data.water_hints.product.catalog_id', 'CH0089')
        ->assertJsonPath('data.water_hints.product.evidence.record_id', 'CH0089');

    $firstId = (int) $first->json('data.measurement.id');
    expect($first->json('data.measurement.values.ph'))->toBe(7.9)
        ->and($first->json('data.measurement.values.temp_c'))->toBe(24.5)
        ->and($first->json('data.measurement.values.no3'))->toEqual(15)
        ->and($first->json('data.water_hints.hints'))->not->toBeEmpty()
        ->and($first->json('data.water_hints.hints.0.evidence'))->not->toBeEmpty()
        ->and($first->json('data.water_hints.hints.0.evidence.0.record_id'))->toBe('FN0029');

    // Ponowne wysłanie z tym samym idempotency_key (kolejka offline) zwraca 200 i ten sam rekord.
    $replay = $this->withToken($token)
        ->postJson("/api/v1/tanks/{$tank->id}/measurements", $payload)
        ->assertOk()
        ->assertJsonPath('data.measurement.id', $firstId)
        ->assertJsonPath('data.measurement.idempotency_key', 'offline-op-001')
        ->assertJsonPath('data.water_hints.product.catalog_id', 'CH0089');

    expect($replay->json('data.measurement.id'))->toBe($firstId)
        ->and(Measurement::where('tank_id', $tank->id)->count())->toBe(1);

    // Dedykowany endpoint GET /water-hints zwraca raport z dowodami.
    $hintsResponse = $this->withToken($token)
        ->getJson("/api/v1/tanks/{$tank->id}/water-hints")
        ->assertOk()
        ->assertJsonPath('data.measurement.id', $firstId)
        ->assertJsonPath('data.stale', false)
        ->assertJsonPath('data.product.catalog_id', 'CH0089');

    expect($hintsResponse->json('data.age_in_days'))->toBe(0)
        ->and($hintsResponse->json('data.hints.0.evidence.0.text'))->toContain('FN0029');
});

it('limits measurement history according to user access and gates trends behind fishroom access', function (): void {
    Carbon::setTestNow('2026-12-09 12:00:00');
    shopSetting(SettingKey::MeasurementTrends, ['min_points' => 3, 'windows_days' => [7, 30, 90]]);

    $freeUser = aquarist(fishroom: false);
    $freeTank = tankFor($freeUser);
    $freeToken = api4MobileToken($freeUser);

    for ($i = 0; $i < 4; $i++) {
        measure($freeUser, $freeTank->id, ['ph' => (string) (7.0 + $i * 0.1)], now()->subDays(5 - $i));
    }
    measure($freeUser, $freeTank->id, ['ph' => '6.5'], now()->subDays(45));

    // Konto bezpłatne widzi historię z ostatnich 30 dni (starsze pomiary ukryte, ale zachowane), a trendy zwracają 403 w formacie ApiError.
    $this->withToken($freeToken)
        ->getJson("/api/v1/tanks/{$freeTank->id}/measurements")
        ->assertOk()
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('meta.full_history', false)
        ->assertJsonPath('meta.history_days_limit', 30)
        ->assertJsonPath('meta.has_older_measurements', true);

    $this->withToken($freeToken)
        ->getJson("/api/v1/tanks/{$freeTank->id}/trends?days=30")
        ->assertForbidden()
        ->assertJsonPath('error.code', 'fishroom_required')
        ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);

    // Konto Fishroom (Pro) widzi pełną historię oraz wyliczone trendy dla 7/30/90 dni.
    $proUser = aquarist(fishroom: true);
    $proTank = tankFor($proUser);
    $proToken = api4MobileToken($proUser);

    measure($proUser, $proTank->id, ['ph' => '7.0'], now()->subDays(4));
    measure($proUser, $proTank->id, ['ph' => '7.2'], now()->subDays(2));
    measure($proUser, $proTank->id, ['ph' => '7.4'], now()->subDay());
    measure($proUser, $proTank->id, ['ph' => '7.5'], now()->subHours(2));
    measure($proUser, $proTank->id, ['ph' => '6.8'], now()->subDays(45));

    $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/measurements")
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonPath('meta.full_history', true);

    $trends7 = $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/trends?days=7")
        ->assertOk()
        ->assertJsonPath('data.window_days', 7)
        ->assertJsonPath('data.available_windows', [7, 30, 90])
        ->assertJsonPath('data.trends.0.parameter', 'ph')
        ->assertJsonPath('data.trends.0.point_count', 4)
        ->assertJsonPath('data.trends.0.enough_data', true);

    expect($trends7->json('data.trends.0.first_value'))->toEqual(7)
        ->and($trends7->json('data.trends.0.last_value'))->toBe(7.5)
        ->and($trends7->json('data.trends.0.delta'))->toBe(0.5)
        ->and($trends7->json('data.trends.0.points.0.measured_at'))->toEndWith('Z');

    $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/trends?days=90")
        ->assertOk()
        ->assertJsonPath('data.window_days', 90)
        ->assertJsonPath('data.trends.0.point_count', 5);

    // Nieprawidłowe okno dni zwraca 422 w formacie ApiError.
    $this->withToken($proToken)
        ->getJson("/api/v1/tanks/{$proTank->id}/trends?days=15")
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');
});
