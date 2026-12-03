<?php

use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Actions\SaveShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\ShopWebhookDelivery;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopWebhookEvent;
use App\Domain\Shops\Webhooks\WebhookDnsResolver;
use App\Filament\Resources\Shops\Pages\ViewShop;
use App\Filament\Shop\Pages\ApiIntegrationPage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    Http::preventStrayRequests();

    $this->app->bind(WebhookDnsResolver::class, static fn (): WebhookDnsResolver => new class implements WebhookDnsResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
});

it('lets the shop owner create/revoke API tokens and configure/ping webhooks from the shop panel', function (): void {
    [$shop, $owner] = openShop();
    inShopPanel($shop, $owner);

    Http::fake([
        'https://erp.panel-test.pl/*' => Http::response(['ok' => true], 200),
    ]);

    expect(ApiIntegrationPage::canAccess())->toBeTrue();

    $component = Livewire::test(ApiIntegrationPage::class)
        ->set('tokenName', 'Kolektor Mokotów')
        ->set('tokenAbilities', [ShopApiAbility::StockWrite->value, ShopApiAbility::OrdersRead->value])
        ->call('createToken');

    $plainToken = $component->get('newlyCreatedToken');
    expect($plainToken)->toBeString()->toContain('akw_shop_')
        ->and($shop->tokens()->count())->toBe(1);

    $tokenId = (int) $shop->tokens()->firstOrFail()->getKey();

    $component->call('revokeToken', $tokenId);
    expect($shop->tokens()->count())->toBe(0);

    // Konfiguracja webhooka, jednorazowe wyświetlenie sekretu, rotacja i testowy ping
    $component
        ->set('webhookUrl', 'https://erp.panel-test.pl/webhooks/aikwarium')
        ->set('webhookEvents', [ShopWebhookEvent::OrderCreated->value])
        ->set('webhookActive', true)
        ->call('saveWebhook');

    $firstSecret = $component->get('newlyCreatedWebhookSecret');
    expect($firstSecret)->toBeString()->toStartWith('whsec_')
        ->and(ShopWebhookEndpoint::where('shop_id', $shop->id)->exists())->toBeTrue();

    $component->call('rotateWebhookSecret');
    $rotatedSecret = $component->get('newlyCreatedWebhookSecret');
    expect($rotatedSecret)->toBeString()->toStartWith('whsec_')->not->toBe($firstSecret);

    $component->call('sendWebhookPing')
        ->assertSee('delivered');

    expect(ShopWebhookDelivery::where('shop_id', $shop->id)->where('event_type', ShopWebhookEvent::Ping->value)->count())
        ->toBe(1);
});

it('blocks shop staff from accessing API tokens and webhook secrets', function (): void {
    [$shop, $owner] = openShop();
    $staff = staffOf($shop, $owner);

    inShopPanel($shop, $staff);
    expect(ApiIntegrationPage::canAccess())->toBeFalse();

    $this->actingAs($staff)
        ->get("/panel-sklepu/{$shop->id}/integracja-api")
        ->assertForbidden();

    expect(fn () => app(CreateShopApiToken::class)->handle($staff, $shop, 'Próba', [ShopApiAbility::StockWrite->value]))
        ->toThrow(AuthorizationException::class);

    expect(fn () => app(SaveShopWebhookEndpoint::class)->handle($staff, $shop, 'https://erp.panel-test.pl/hook', [ShopWebhookEvent::OrderCreated->value]))
        ->toThrow(AuthorizationException::class);
});

it('shows disabled webhook diagnostics in admin shop view without exposing signing secrets', function (): void {
    [$shop, $owner] = openShop();
    $saved = app(SaveShopWebhookEndpoint::class)->handle(
        $owner,
        $shop,
        'https://erp.admin-diag.pl/hook',
        [ShopWebhookEvent::OrderCreated->value],
    );
    $saved->endpoint->forceFill([
        'active' => false,
        'consecutive_failures' => 20,
        'disabled_at' => now(),
        'disabled_reason' => 'Automatycznie wyłączono po 20 kolejnych błędach: HTTP 503.',
    ])->save();

    Filament::setCurrentPanel('admin');
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->actingAs($admin, 'admin');

    Livewire::test(ViewShop::class, ['record' => $shop->getRouteKey()])
        ->assertSee('Integracja API i webhooki')
        ->assertSee('https://erp.admin-diag.pl/hook')
        ->assertSee('Automatycznie wyłączono po 20 kolejnych błędach')
        ->assertDontSee((string) $saved->plainSecret);
});
