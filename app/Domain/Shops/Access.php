<?php

namespace App\Domain\Shops;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\ShopBackofficeDecision;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\MemberRole;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopDpaAcceptance;
use App\Domain\Shops\Models\ShopState;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/** Bramka modułu: członkostwo w sklepie oraz prawo odczytu/zapisu zaplecza magazynu (sprawdzane na serwerze). */
class Access
{
    public function __construct(private ?Settings $settings = null) {}

    public function isMember(User $actor, int $shopId): bool
    {
        return ! $actor->isSuspended() && Member::withoutGlobalScopes()->where('shop_id', $shopId)->where('user_id', $actor->id)->exists();
    }

    public function isOwner(User $actor, int $shopId): bool
    {
        return ! $actor->isSuspended()
            && Member::withoutGlobalScopes()->where('shop_id', $shopId)->where('user_id', $actor->id)->where('role', MemberRole::Owner->value)->exists();
    }

    public function authorizeMember(User $actor, int $shopId): void
    {
        $this->isMember($actor, $shopId) || throw new AuthorizationException('Brak dostępu do tego sklepu.');
    }

    public function authorizeOwner(User $actor, int $shopId): void
    {
        $this->isOwner($actor, $shopId) || throw new AuthorizationException('Ta czynność wymaga właściciela sklepu.');
    }

    public function supportsProducts(Shop $shop): bool
    {
        return $shop->supportsProducts();
    }

    public function supportsServices(Shop $shop): bool
    {
        return $shop->supportsServices();
    }

    public function authorizeProducts(User $actor, Shop $shop): void
    {
        $this->authorizeMember($actor, $shop->id);
        $this->supportsProducts($shop) || throw new AuthorizationException('Ten profil nie obsługuje sprzedaży produktów. Włącz sprzedaż produktów w danych firmy.');
    }

    public function authorizeServices(User $actor, Shop $shop): void
    {
        $this->authorizeMember($actor, $shop->id);
        $this->supportsServices($shop) || throw new AuthorizationException('Ten profil nie obsługuje ofert usług. Włącz usługi w danych firmy.');
    }

    public function currentDpaVersion(): string
    {
        /** @var array<string, mixed> $dpa */
        $dpa = $this->settings()->get(SettingKey::ShopDpaTerms);

        return (string) ($dpa['version'] ?? '1.0');
    }

    public function hasAcceptedCurrentDpa(Shop $shop): bool
    {
        return ShopDpaAcceptance::query()
            ->where('shop_id', $shop->id)
            ->where('version', $this->currentDpaVersion())
            ->exists();
    }

    public function canWriteBackoffice(Shop $shop, ?User $actor = null): bool
    {
        return $this->evaluateBackoffice($shop, true, $actor)->allowed;
    }

    public function canReadBackoffice(Shop $shop, ?User $actor = null): bool
    {
        return $this->evaluateBackoffice($shop, false, $actor)->allowed;
    }

    public function authorizeBackofficeWrite(User $actor, Shop $shop): void
    {
        $decision = $this->evaluateBackoffice($shop, true, $actor);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
    }

    public function authorizeBackofficeRead(User $actor, Shop $shop): void
    {
        $decision = $this->evaluateBackoffice($shop, false, $actor);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do odczytu modułu magazynu.');
    }

    public function evaluateBackoffice(Shop $shop, bool $write, ?User $actor = null): ShopBackofficeDecision
    {
        if ($actor !== null && ! $this->isMember($actor, $shop->id)) {
            return new ShopBackofficeDecision(false, 'not_shop_member', 'Brak dostępu do tego sklepu.');
        }

        if (! $this->supportsProducts($shop)) {
            return new ShopBackofficeDecision(
                false,
                'service_provider_only',
                'Moduł magazynu jest dostępny wyłącznie dla sklepów sprzedających produkty.',
            );
        }

        /** @var array<string, mixed> $billing */
        $billing = $this->settings()->get(SettingKey::ShopBilling);
        $status = $this->resolveBackofficeBilling($shop, $billing);

        if ($write) {
            if (! in_array($shop->state, [ShopState::Preparation, ShopState::Active], true)) {
                return new ShopBackofficeDecision(false, 'shop_inactive', 'Moduł magazynu wymaga aktywnego sklepu lub sklepu w przygotowaniu.');
            }

            if (! $this->hasAcceptedCurrentDpa($shop)) {
                return new ShopBackofficeDecision(
                    false,
                    'dpa_required',
                    'Wymagana jest akceptacja aktualnej umowy powierzenia przetwarzania danych (RODO) przez właściciela sklepu.',
                );
            }

            if (! $status['canWrite']) {
                return $status['canRead']
                    ? new ShopBackofficeDecision(
                        false,
                        'backoffice_read_only',
                        'Okres abonamentowy i karencja wygasły. Zapisy w magazynie są zablokowane; odczyt i eksport danych pozostają dostępne.',
                    )
                    : new ShopBackofficeDecision(false, 'backoffice_expired', 'Brak aktywnego planu z dostępem do modułu magazynu.');
            }

            return new ShopBackofficeDecision(true, 'backoffice_active');
        }

        if (! in_array($shop->state, [ShopState::Preparation, ShopState::Active, ShopState::Suspended, ShopState::Ended], true)) {
            return new ShopBackofficeDecision(false, 'shop_inactive', 'Sklep nie ma dostępu do modułu magazynu.');
        }

        if (! $status['canRead']) {
            return new ShopBackofficeDecision(false, 'backoffice_expired', 'Okres dostępu do odczytu i eksportu danych magazynu wygasł.');
        }

        return new ShopBackofficeDecision(true, $status['readOnlyWindow'] ? 'backoffice_export_only' : 'backoffice_active');
    }

    /**
     * @param  array<string, mixed>  $billing
     * @return array{canWrite: bool, canRead: bool, readOnlyWindow: bool}
     */
    private function resolveBackofficeBilling(Shop $shop, array $billing): array
    {
        if ((bool) ($billing['pilot_free'] ?? true)) {
            return ['canWrite' => true, 'canRead' => true, 'readOnlyWindow' => false];
        }

        if ($shop->billing_plan !== null) {
            /** @var list<array<string, mixed>> $plans */
            $plans = is_array($billing['plans'] ?? null) ? $billing['plans'] : [];
            $plan = collect($plans)->firstWhere('code', $shop->billing_plan);
            if ($plan === null || ! (bool) ($plan['backoffice_enabled'] ?? false)) {
                return ['canWrite' => false, 'canRead' => false, 'readOnlyWindow' => false];
            }
        }

        $trialDays = (int) ($billing['trial_days'] ?? 0);
        $graceDays = (int) ($billing['grace_days'] ?? 0);
        $exportOnlyDays = (int) ($billing['export_only_days'] ?? 0);

        $endsAt = $shop->plan_ends_at ?? ($shop->created_at ?? now())->copy()->addDays($trialDays);
        $writeUntil = $endsAt->copy()->addDays($graceDays);
        $readUntil = $writeUntil->copy()->addDays($exportOnlyDays);
        $now = now();

        $canWrite = $now->lt($writeUntil);
        $canRead = $now->lt($readUntil);

        return [
            'canWrite' => $canWrite,
            'canRead' => $canRead,
            'readOnlyWindow' => ! $canWrite && $canRead,
        ];
    }

    private function settings(): Settings
    {
        return $this->settings ??= app(Settings::class);
    }
}
