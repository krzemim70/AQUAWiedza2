<?php

namespace App\Providers;

use App\Domain\Advisor\CreatorBundle;
use App\Domain\Advisor\MobileCatalogBundle;
use App\Domain\Advisor\Models\AssistantDailyUsage;
use App\Domain\Advisor\Policies\AssistantPolicy;
use App\Domain\Analytics\Models\FunnelEvent;
use App\Domain\Aquarium\Actions\ProcessPickedUpOrderSupplies;
use App\Domain\Aquarium\Actions\SendLowStockNotices;
use App\Domain\Aquarium\Contracts\LowStockNotifier;
use App\Domain\Aquarium\Events\MeasurementRecorded;
use App\Domain\Aquarium\Events\TankCreated;
use App\Domain\Aquarium\Models\JournalEntry;
use App\Domain\Aquarium\Models\Reminder;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\Aquarium\Policies\JournalEntryPolicy;
use App\Domain\Aquarium\Policies\ReminderPolicy;
use App\Domain\Aquarium\Policies\TankPlanPolicy;
use App\Domain\Aquarium\Policies\TankPolicy;
use App\Domain\Aquarium\Policies\TankSupplyPolicy;
use App\Domain\Aquarium\Policies\TankSupplyRestockProposalPolicy;
use App\Domain\Campaigns\Models\AdBanner;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\Campaigns\Policies\AdBannerPolicy;
use App\Domain\Campaigns\Policies\AdSlotPolicy;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Events\ProTrialStarted;
use App\Domain\IdentityAccess\LegacyAwareHasher;
use App\Domain\IdentityAccess\Models\AccessChange;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Policies\ProTrialPolicy;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\SimulationFact;
use App\Domain\KnowledgeBase\Policies\EntryPolicy;
use App\Domain\KnowledgeBase\Policies\PhotoPolicy;
use App\Domain\KnowledgeBase\Policies\RecordSpecPolicy;
use App\Domain\KnowledgeBase\Policies\SimulationFactPolicy;
use App\Domain\Notifications\Contracts\MobilePushDevices;
use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Domain\Notifications\Contracts\PushTransport;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Notifications\Models\NotificationUserSetting;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Policies\MobilePushDevicePolicy;
use App\Domain\Notifications\Policies\NotificationPreferencePolicy;
use App\Domain\Notifications\WebPushTransport;
use App\Domain\Settings\SettingChanged;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Actions\EvaluateShop;
use App\Domain\Shops\Actions\NotifyCityShopAlerts;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Contracts\PaymentGateway;
use App\Domain\Shops\DatabaseMerchantVerification;
use App\Domain\Shops\Events\CartItemAdded;
use App\Domain\Shops\Events\LocationActivated;
use App\Domain\Shops\Events\OrderPickedUp;
use App\Domain\Shops\Events\OrdersPlaced;
use App\Domain\Shops\Gateways\DisabledPaymentGateway;
use App\Domain\Shops\Gateways\FakePaymentGateway;
use App\Domain\Shops\Models\CityShopAlert;
use App\Domain\Shops\Models\FeaturedOffer;
use App\Domain\Shops\Models\ShippingMethod;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopArchiveExport;
use App\Domain\Shops\Models\ShopCategory;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\OnlinePayments;
use App\Domain\Shops\Policies\CityShopAlertPolicy;
use App\Domain\Shops\Policies\FeaturedOfferPolicy;
use App\Domain\Shops\Policies\ShippingMethodPolicy;
use App\Domain\Shops\Policies\ShopArchivePolicy;
use App\Domain\Shops\Policies\ShopCategoryPolicy;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Policies\ServiceCategoryPolicy;
use App\Domain\Shops\Services\Policies\ServiceOfferPolicy;
use App\Domain\Shops\Services\Policies\ServiceRequestPolicy;
use App\Domain\Shops\Webhooks\SystemWebhookDnsResolver;
use App\Domain\Shops\Webhooks\WebhookDnsResolver;
use App\Filament\Notifications\FilamentPanelAlerts;
use App\Http\Analytics\WebAnalytics;
use App\Models\User;
use App\View\TankResultCards;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Events\NotificationSkipped;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Laravel\Sanctum\PersonalAccessToken;
use SocialiteProviders\Apple\Provider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Settings::class);
        $this->app->bind(PushTransport::class, WebPushTransport::class);
        $this->app->bind(LowStockNotifier::class, SendLowStockNotices::class);
        $this->app->bind(PanelAlerts::class, FilamentPanelAlerts::class);
        $this->app->bind(MerchantVerification::class, DatabaseMerchantVerification::class);
        $this->app->bind(WebhookDnsResolver::class, SystemWebhookDnsResolver::class);
        $this->app->singleton(FakePaymentGateway::class);
        $this->app->bind(PaymentGateway::class, function ($app): PaymentGateway {
            $driver = OnlinePayments::driver();

            if ($driver === '' || $driver === 'disabled') {
                return $app->make(DisabledPaymentGateway::class);
            }

            if ($driver === 'fake') {
                return OnlinePayments::fakeAllowed()
                    ? $app->make(FakePaymentGateway::class)
                    : $app->make(DisabledPaymentGateway::class);
            }

            throw new InvalidArgumentException('Nieobsługiwany sterownik operatora płatności: '.$driver);
        });
    }

    public function boot(): void
    {
        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('apple', Provider::class);
        });

        View::composer('advisor.tank', TankResultCards::class);

        // hasła zaimportowane z WordPressa działają do pierwszego logowania, potem są przepisywane na bcrypt
        Hash::extend('bcrypt', fn () => new LegacyAwareHasher(config('hashing.bcrypt', [])));

        // bramki admina to ta sama decyzja co wejście do panelu (ResolveAccess)
        $admin = fn (User $user) => app(ResolveAccess::class)->handle($user, Feature::AdminPanel)->allowed;
        Gate::define('manage-settings', $admin);
        Gate::define('manage-users', $admin);
        Gate::define('manage-knowledge', fn (User $user) => app(ResolveAccess::class)->handle($user, Feature::KnowledgeBaseEdit)->allowed);
        Gate::policy(AccessChange::class, ProTrialPolicy::class);
        Gate::policy(Tank::class, TankPolicy::class);
        Gate::policy(Reminder::class, ReminderPolicy::class);
        Gate::policy(JournalEntry::class, JournalEntryPolicy::class);
        Gate::policy(TankSupply::class, TankSupplyPolicy::class);
        Gate::policy(TankSupplyRestockProposal::class, TankSupplyRestockProposalPolicy::class);
        Gate::policy(TankPlan::class, TankPlanPolicy::class);
        Gate::policy(AssistantDailyUsage::class, AssistantPolicy::class);
        Gate::policy(AdSlot::class, AdSlotPolicy::class);
        Gate::policy(AdBanner::class, AdBannerPolicy::class);
        Gate::policy(Entry::class, EntryPolicy::class);
        Gate::policy(Photo::class, PhotoPolicy::class);
        Gate::policy(RecordSpec::class, RecordSpecPolicy::class);
        Gate::policy(SimulationFact::class, SimulationFactPolicy::class);
        Gate::policy(NotificationUserSetting::class, NotificationPreferencePolicy::class);
        Gate::policy(MobilePushDevice::class, MobilePushDevicePolicy::class);
        Gate::policy(CityShopAlert::class, CityShopAlertPolicy::class);
        Gate::policy(FeaturedOffer::class, FeaturedOfferPolicy::class);
        Gate::policy(ShopArchiveExport::class, ShopArchivePolicy::class);
        Gate::policy(ShopCategory::class, ShopCategoryPolicy::class);
        Gate::policy(ShippingMethod::class, ShippingMethodPolicy::class);
        Gate::policy(ServiceCategory::class, ServiceCategoryPolicy::class);
        Gate::policy(ServiceOffer::class, ServiceOfferPolicy::class);
        Gate::policy(ServiceRequest::class, ServiceRequestPolicy::class);

        $bundleKeys = [
            SettingKey::CompatSeverity->value => SettingKey::CompatSeverity,
            SettingKey::CalculatorLimits->value => SettingKey::CalculatorLimits,
            SettingKey::FitThresholds->value => SettingKey::FitThresholds,
            SettingKey::SearchMinChars->value => SettingKey::SearchMinChars,
            SettingKey::ShowTestPhotos->value => SettingKey::ShowTestPhotos,
            SettingKey::CreatorSimulation->value => SettingKey::CreatorSimulation,
        ];

        Event::listen(LocationActivated::class, static function (LocationActivated $event): void {
            app(NotifyCityShopAlerts::class)->handle($event);
        });

        Event::listen(OrderPickedUp::class, static function (OrderPickedUp $event): void {
            app(ProcessPickedUpOrderSupplies::class)->handle($event);
        });

        Event::listen(NotificationSending::class, static fn (NotificationSending $event): ?bool => app(NotificationGate::class)->beforeDeliver($event));
        Event::listen(NotificationSent::class, static function (NotificationSent $event): void {
            app(NotificationGate::class)->afterDelivered($event);
        });
        Event::listen(NotificationSkipped::class, static function (NotificationSkipped $event): void {
            app(NotificationGate::class)->afterSkipped($event);
        });
        Event::listen(NotificationFailed::class, static function (NotificationFailed $event): void {
            app(NotificationGate::class)->afterFailed($event);
        });

        PersonalAccessToken::deleting(static function (PersonalAccessToken $token): void {
            $tokenId = (int) $token->getKey();
            if ($tokenId > 0) {
                app(MobilePushDevices::class)->deleteForToken($tokenId);
            }
        });

        // zmiana progu lub limitu uruchamia ponowną ocenę sklepów w przygotowaniu oraz odświeżenie pakietu kreatora
        Event::listen(SettingChanged::class, function (SettingChanged $event) use ($bundleKeys) {
            if ($event->version->key === SettingKey::ShopActivation->value) {
                app(Settings::class)->forget(SettingKey::ShopActivation); // zdarzenie wychodzi przed odświeżeniem pamięci w ChangeSetting
                Shop::where('state', ShopState::Preparation->value)->each(fn (Shop $shop) => app(EvaluateShop::class)->handle($shop));
            }

            if (isset($bundleKeys[$event->version->key])) {
                app(Settings::class)->forget($bundleKeys[$event->version->key]);
                app(CreatorBundle::class)->rebuild();
                app(MobileCatalogBundle::class)->forget();
            }
        });

        Event::listen(Registered::class, function (Registered $event): void {
            if ($event->user instanceof User) {
                app(WebAnalytics::class)->record(
                    FunnelEvent::Registration,
                    ['account_type' => $event->user->type->value],
                    userId: $event->user->id,
                );
            }
        });

        Event::listen(Verified::class, function (Verified $event): void {
            if ($event->user instanceof User) {
                $userId = $event->user->id;
                DB::afterCommit(static function () use ($userId): void {
                    app(WebAnalytics::class)->record(FunnelEvent::EmailVerified, userId: $userId);
                });
            }
        });

        Event::listen(TankCreated::class, function (TankCreated $event): void {
            if ($event->isFirst) {
                app(WebAnalytics::class)->record(FunnelEvent::FirstTank, userId: $event->userId);
            }
        });

        Event::listen(MeasurementRecorded::class, function (MeasurementRecorded $event): void {
            if ($event->isFirst) {
                app(WebAnalytics::class)->record(FunnelEvent::FirstMeasurement, userId: $event->userId);
            }
        });

        Event::listen(CartItemAdded::class, function (CartItemAdded $event): void {
            app(WebAnalytics::class)->record(
                FunnelEvent::CartAdd,
                ['offer_id' => $event->offerId, 'shop_id' => $event->shopId],
                userId: $event->userId,
            );
        });

        Event::listen(OrdersPlaced::class, function (OrdersPlaced $event): void {
            app(WebAnalytics::class)->record(
                FunnelEvent::OrderPlaced,
                ['orders_count' => $event->ordersCount],
                userId: $event->userId,
            );
        });

        Event::listen(ProTrialStarted::class, function (ProTrialStarted $event): void {
            app(WebAnalytics::class)->record(
                FunnelEvent::ProTrialStart,
                ['trial_days' => $event->trialDays],
                userId: $event->userId,
            );
        });
    }
}
