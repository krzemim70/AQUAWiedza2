<?php

namespace App\Filament\Shop\Pages;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Actions\CreateShopApiToken;
use App\Domain\Shops\Actions\RevokeShopApiToken;
use App\Domain\Shops\Actions\RotateShopWebhookSecret;
use App\Domain\Shops\Actions\SaveShopWebhookEndpoint;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Domain\Shops\Models\ShopWebhookDelivery;
use App\Domain\Shops\Models\ShopWebhookEndpoint;
use App\Domain\Shops\Models\ShopWebhookEvent;
use App\Domain\Shops\Webhooks\EnqueueShopWebhook;
use App\Filament\Shop\Support;
use App\Models\User;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Zarządzanie tokenami API sklepu (Sanctum) oraz subskrypcją wychodzących webhooków (wyłącznie właściciel sklepu).
 */
class ApiIntegrationPage extends Page
{
    protected static ?string $title = 'Integracja API';

    protected static ?string $slug = 'integracja-api';

    protected static string|UnitEnum|null $navigationGroup = 'Sklep';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?int $navigationSort = 4;

    /** @var string|array<string> */
    protected static string|array $routeMiddleware = 'access:shop_panel';

    protected ?string $subheading = 'Tokeny dostępowe API sklepu, webhooki HMAC-SHA256 oraz historia dostarczeń.';

    protected string $view = 'filament.shop.pages.api-integration';

    public string $tokenName = '';

    /** @var list<string> */
    public array $tokenAbilities = ['stock:write'];

    public ?string $tokenExpiresAt = null;

    public ?string $newlyCreatedToken = null;

    public ?string $tokenError = null;

    public string $webhookUrl = '';

    /** @var list<string> */
    public array $webhookEvents = ['order.created', 'order.state_changed'];

    public bool $webhookActive = true;

    public ?string $newlyCreatedWebhookSecret = null;

    public ?string $webhookError = null;

    public ?string $pingStatusMessage = null;

    public static function canAccess(): bool
    {
        $actor = Filament::auth()->user();
        $shop = Filament::getTenant();

        return $actor instanceof User
            && $shop instanceof Shop
            && app(Access::class)->isOwner($actor, $shop->id)
            && app(Access::class)->supportsProducts($shop);
    }

    public function mount(): void
    {
        $endpoint = ShopWebhookEndpoint::where('shop_id', Support::shop()->id)->first();
        if ($endpoint !== null) {
            $this->webhookUrl = $endpoint->url;
            $this->webhookEvents = $endpoint->events;
            $this->webhookActive = $endpoint->active;
        }
    }

    public function createToken(): void
    {
        $this->tokenError = null;
        $this->newlyCreatedToken = null;

        try {
            $expiresAt = filled($this->tokenExpiresAt)
                ? Carbon::parse((string) $this->tokenExpiresAt, (string) config('app.display_timezone'))->endOfDay()->utc()
                : null;

            $created = app(CreateShopApiToken::class)->handle(
                actor: Support::user(),
                shop: Support::shop(),
                name: $this->tokenName,
                abilities: $this->tokenAbilities,
                expiresAt: $expiresAt,
            );
        } catch (ValidationException $e) {
            $this->tokenError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->tokenError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->tokenError = $e->getMessage();
            Notification::make()->danger()->title($this->tokenError)->send();

            return;
        }

        $this->newlyCreatedToken = $created->plainTextToken;
        $this->tokenName = '';
        $this->tokenExpiresAt = null;

        Notification::make()
            ->success()
            ->title('Utworzono token API sklepu')
            ->body('Skopiuj pełny token teraz. Nie będzie można go wyświetlić ponownie.')
            ->send();
    }

    public function revokeToken(int $tokenId): void
    {
        $this->tokenError = null;
        $this->newlyCreatedToken = null;

        try {
            app(RevokeShopApiToken::class)->handle(Support::user(), Support::shop(), $tokenId);
        } catch (ValidationException $e) {
            $this->tokenError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->tokenError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->tokenError = $e->getMessage();
            Notification::make()->danger()->title($this->tokenError)->send();

            return;
        }

        Notification::make()->success()->title('Unieważniono token API')->send();
    }

    public function revokeAllTokens(): void
    {
        $this->tokenError = null;
        $this->newlyCreatedToken = null;

        try {
            $count = app(RevokeShopApiToken::class)->revokeAll(Support::user(), Support::shop());
        } catch (AuthorizationException $e) {
            $this->tokenError = $e->getMessage();
            Notification::make()->danger()->title($this->tokenError)->send();

            return;
        }

        Notification::make()->success()->title("Unieważniono tokenów: {$count}")->send();
    }

    public function saveWebhook(): void
    {
        $this->webhookError = null;
        $this->newlyCreatedWebhookSecret = null;
        $this->pingStatusMessage = null;

        try {
            $result = app(SaveShopWebhookEndpoint::class)->handle(
                actor: Support::user(),
                shop: Support::shop(),
                url: $this->webhookUrl,
                events: $this->webhookEvents,
                active: $this->webhookActive,
            );
        } catch (ValidationException $e) {
            $this->webhookError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->webhookError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->webhookError = $e->getMessage();
            Notification::make()->danger()->title($this->webhookError)->send();

            return;
        }

        $this->webhookUrl = $result->endpoint->url;
        $this->webhookEvents = $result->endpoint->events;
        $this->webhookActive = $result->endpoint->active;

        if ($result->plainSecret !== null) {
            $this->newlyCreatedWebhookSecret = $result->plainSecret;
        }

        Notification::make()
            ->success()
            ->title('Zapisano konfigurację webhooków')
            ->send();
    }

    public function rotateWebhookSecret(): void
    {
        $this->webhookError = null;
        $this->newlyCreatedWebhookSecret = null;

        try {
            $result = app(RotateShopWebhookSecret::class)->handle(Support::user(), Support::shop());
        } catch (ValidationException $e) {
            $this->webhookError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->webhookError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->webhookError = $e->getMessage();
            Notification::make()->danger()->title($this->webhookError)->send();

            return;
        }

        $this->newlyCreatedWebhookSecret = $result->newSecret;

        Notification::make()
            ->success()
            ->title('Wygenerowano nowy sekret HMAC')
            ->body('Poprzedni klucz pozostaje ważny w oknie przejściowym.')
            ->send();
    }

    public function sendWebhookPing(): void
    {
        $this->webhookError = null;
        $this->pingStatusMessage = null;

        try {
            $delivery = app(EnqueueShopWebhook::class)->ping(Support::user(), Support::shop());
        } catch (ValidationException $e) {
            $this->webhookError = collect($e->errors())->flatten()->implode(' ');
            Notification::make()->danger()->title($this->webhookError)->send();

            return;
        } catch (AuthorizationException $e) {
            $this->webhookError = $e->getMessage();
            Notification::make()->danger()->title($this->webhookError)->send();

            return;
        }

        $delivery->refresh();
        $statusInfo = $delivery->last_http_status !== null ? " (HTTP {$delivery->last_http_status})" : '';
        $this->pingStatusMessage = "Zarejestrowano przesyłkę testową {$delivery->public_id}, status: {$delivery->state}{$statusInfo}.";

        Notification::make()
            ->success()
            ->title('Wysłano testowy ping webhooka')
            ->body($this->pingStatusMessage)
            ->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $shop = Support::shop();
        /** @var array<string, mixed> $apiConfig */
        $apiConfig = app(Settings::class)->get(SettingKey::ShopIntegrationApi);
        /** @var array<string, mixed> $inStockPolicy */
        $inStockPolicy = app(Settings::class)->get(SettingKey::ShopInStockPolicy);

        $tokens = $shop->tokens()->orderByDesc('id')->get();
        $endpoint = ShopWebhookEndpoint::where('shop_id', $shop->id)->first();
        $deliveries = ShopWebhookDelivery::where('shop_id', $shop->id)->orderByDesc('id')->limit(20)->get();

        return [
            'shop' => $shop,
            'tokens' => $tokens,
            'abilityCases' => ShopApiAbility::cases(),
            'eventCases' => array_filter(
                ShopWebhookEvent::cases(),
                static fn (ShopWebhookEvent $e): bool => $e !== ShopWebhookEvent::Ping,
            ),
            'endpoint' => $endpoint,
            'deliveries' => $deliveries,
            'maxTokens' => (int) ($apiConfig['max_tokens_per_shop'] ?? 5),
            'freshnessMinutes' => (int) ($inStockPolicy['integration_freshness_minutes'] ?? 15),
            'apiBaseUrl' => url('/api/v1/shop'),
            'tz' => (string) config('app.display_timezone', 'Europe/Warsaw'),
        ];
    }
}
