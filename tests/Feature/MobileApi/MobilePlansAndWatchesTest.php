<?php

use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\Aquarium\Models\TankPlanItem;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Models\RecordWatch;
use App\Models\User;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

function api7PlansToken(User $user, string $device = 'Telefon API7 Plany'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

it('requires a valid mobile token on plans, watches and privacy export endpoints', function (): void {
    $this->getJson('/api/v1/plans')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/plans', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/plans/1')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->patchJson('/api/v1/plans/1', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson('/api/v1/plans/1')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/plans/1/items', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/plans/1/simulate', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/plans/1/shopping-list')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/plans/1/convert')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->getJson('/api/v1/watches')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/watches', [])->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson('/api/v1/watches/1')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->deleteJson('/api/v1/watches/fauna/FN0001')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    $this->postJson('/api/v1/privacy/export')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

it('creates, edits, simulates without persisting, builds shopping list, enforces Free/Pro plan limits and isolates foreign plans', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 150]);

    [$shop, $owner, $location] = openShop('5260250274', 'Sklep Planów');
    $species = faunaIds(3);
    $offer = publishedOffer($owner, $shop, $location, $species[0], qty: 8);

    $freeUser = aquarist(fishroom: false);
    $freeToken = api7PlansToken($freeUser);

    // Utworzenie planu (Free: limit 1 aktywny szkic).
    $created = $this->withToken($freeToken)
        ->postJson('/api/v1/plans', [
            'name' => 'Pierwsze 112 l',
            'type' => 'Roślinne',
            'liters' => 112,
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Pierwsze 112 l')
        ->assertJsonPath('data.size_band', 'medium')
        ->assertJsonPath('data.liters', 112)
        ->assertJsonPath('data.state', TankPlan::DRAFT);

    $planId = (int) $created->json('data.id');

    // Drugi aktywny plan w Free zostaje zablokowany przez SettingKey::PlanLimit.
    $this->withToken($freeToken)
        ->postJson('/api/v1/plans', [
            'name' => 'Drugi plan Free',
            'type' => 'Ogólne / Towarzyskie',
            'size_band' => 'small',
        ])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'plan_limit');

    // Edycja planu aktualizuje parametry i litraż.
    $this->withToken($freeToken)
        ->patchJson("/api/v1/plans/{$planId}", [
            'name' => 'Roślinne 160 l',
            'liters' => 160,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Roślinne 160 l')
        ->assertJsonPath('data.liters', 160)
        ->assertJsonPath('data.size_band', 'medium');

    // Dodanie pozycji do planu.
    $this->withToken($freeToken)
        ->postJson("/api/v1/plans/{$planId}/items", [
            'area' => 'fauna',
            'catalog_id' => $species[0],
            'quantity' => 6,
        ])
        ->assertOk()
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.catalog_id', $species[0])
        ->assertJsonPath('data.items.0.quantity', 6);

    // Symulacja zmian obsady na kopii: nie zapisuje nic do bazy danych.
    $sim = $this->withToken($freeToken)
        ->postJson("/api/v1/plans/{$planId}/simulate", [
            'changes' => [
                ['area' => 'fauna', 'catalog_id' => $species[1], 'quantity' => 5],
            ],
            'size_band' => 'nano',
        ])
        ->assertOk()
        ->assertJsonPath('data.plan_id', $planId)
        ->assertJsonPath('data.persisted', false)
        ->assertJsonPath('data.context.size_band', 'nano')
        ->assertJsonCount(2, 'data.simulated_items');

    expect($sim->json('data.baseline.assessed'))->toBeTrue()
        ->and($sim->json('data.simulated.assessed'))->toBeTrue()
        ->and(TankPlan::findOrFail($planId)->size_band->value)->toBe('medium')
        ->and(TankPlanItem::where('plan_id', $planId)->count())->toBe(1);

    // Lista zakupów planu wskazuje ofertę dla species[0].
    $this->withToken($freeToken)
        ->getJson("/api/v1/plans/{$planId}/shopping-list")
        ->assertOk()
        ->assertJsonCount(1, 'data.groups')
        ->assertJsonPath('data.groups.0.lines.0.offer_id', $offer->id)
        ->assertJsonCount(0, 'data.missing');

    // Cudzy plan zwraca 404 na wszystkich endpointach.
    $proUser = aquarist(fishroom: true);
    $proToken = api7PlansToken($proUser);

    $this->withToken($proToken)->getJson("/api/v1/plans/{$planId}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
    $this->withToken($proToken)->patchJson("/api/v1/plans/{$planId}", ['name' => 'Przejęty'])->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
    $this->withToken($proToken)->postJson("/api/v1/plans/{$planId}/simulate", [])->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
    $this->withToken($proToken)->getJson("/api/v1/plans/{$planId}/shopping-list")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');
    $this->withToken($proToken)->deleteJson("/api/v1/plans/{$planId}")->assertNotFound()->assertJsonPath('error.code', 'resource_not_found');

    // Konto Pro (Fishroom) tworzy wiele planów bez limitu.
    $this->withToken($proToken)
        ->postJson('/api/v1/plans', ['name' => 'Pro 1', 'type' => 'Roślinne', 'size_band' => 'small'])
        ->assertCreated();
    $this->withToken($proToken)
        ->postJson('/api/v1/plans', ['name' => 'Pro 2', 'type' => 'Ogólne / Towarzyskie', 'size_band' => 'large'])
        ->assertCreated();

    $this->withToken($proToken)
        ->getJson('/api/v1/plans')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.plan_limit', null)
        ->assertJsonPath('meta.can_create', true);

    // Usunięcie planu przez właściciela.
    $this->withToken($freeToken)
        ->deleteJson("/api/v1/plans/{$planId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(TankPlan::find($planId))->toBeNull();
});

it('lists, adds and removes record watches and enforces Free/Pro limits from admin setting', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::ShopWatch, ['tank' => 1, 'fishroom' => 3, 'retention_days' => 14]);

    $species = faunaIds(3);

    $freeUser = aquarist(fishroom: false);
    $freeToken = api7PlansToken($freeUser);

    // Dodanie pierwszej obserwacji (limit Free = 1).
    $first = $this->withToken($freeToken)
        ->postJson('/api/v1/watches', [
            'area' => 'fauna',
            'legacy_id' => $species[0],
        ])
        ->assertCreated()
        ->assertJsonPath('data.area', 'fauna')
        ->assertJsonPath('data.legacy_id', $species[0])
        ->assertJsonPath('data.status', 'pending');

    $watchId = (int) $first->json('data.id');
    expect($first->json('data'))->not->toHaveKey('activation');

    // Przekroczenie limitu Free (1) zwraca 422.
    $this->withToken($freeToken)
        ->postJson('/api/v1/watches', [
            'area' => 'fauna',
            'legacy_id' => $species[1],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed');

    // Lista obserwacji zwraca metadane limitu.
    $this->withToken($freeToken)
        ->getJson('/api/v1/watches')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.pending_count', 1)
        ->assertJsonPath('meta.limit', 1)
        ->assertJsonPath('meta.can_add', false);

    // Konto Pro (limit 3) może dodać wiele obserwacji; nie może usunąć cudzej obserwacji (404).
    $proUser = aquarist(fishroom: true);
    $proToken = api7PlansToken($proUser);

    $this->withToken($proToken)
        ->deleteJson("/api/v1/watches/{$watchId}")
        ->assertNotFound()
        ->assertJsonPath('error.code', 'resource_not_found');

    $this->withToken($proToken)
        ->postJson('/api/v1/watches', ['area' => 'fauna', 'legacy_id' => $species[0]])
        ->assertCreated();
    $this->withToken($proToken)
        ->postJson('/api/v1/watches', ['area' => 'fauna', 'legacy_id' => $species[1]])
        ->assertCreated();

    $this->withToken($proToken)
        ->getJson('/api/v1/watches')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.limit', 3)
        ->assertJsonPath('meta.can_add', true);

    // Usunięcie po ID i usunięcie po parze area/id.
    $this->withToken($freeToken)
        ->deleteJson("/api/v1/watches/{$watchId}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    $this->withToken($proToken)
        ->deleteJson("/api/v1/watches/fauna/{$species[0]}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(RecordWatch::where('user_id', $freeUser->id)->pending()->count())->toBe(0)
        ->and(RecordWatch::where('user_id', $proUser->id)->pending()->count())->toBe(1);
});

it('exports own account data via ExportAccount and enforces ExportIntervalMinutes rate limit', function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');
    shopSetting(SettingKey::ExportIntervalMinutes, 30);

    $user = aquarist();
    $token = api7PlansToken($user);

    $response = $this->withToken($token)
        ->postJson('/api/v1/privacy/export')
        ->assertOk()
        ->assertJsonPath('data.account.id', $user->id)
        ->assertJsonPath('data.account.email', $user->email)
        ->assertJsonStructure([
            'data' => [
                'exported_at',
                'account',
                'consents',
                'tanks',
                'tank_plans',
                'mobile_devices',
            ],
        ]);

    expect((string) $response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->json('data.mobile_devices'))->not->toBeEmpty();

    // Ponowne pobranie przed upływem limitu zwraca 429 z Retry-After.
    $this->withToken($token)
        ->postJson('/api/v1/privacy/export')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '1800')
        ->assertJsonPath('error.code', 'rate_limit_exceeded');

    // Po upływie interwału z ustawienia admina eksport jest ponownie dostępny.
    Carbon::setTestNow('2026-12-10 10:31:00');

    $this->withToken($token)
        ->postJson('/api/v1/privacy/export')
        ->assertOk()
        ->assertJsonPath('data.account.id', $user->id);
});
