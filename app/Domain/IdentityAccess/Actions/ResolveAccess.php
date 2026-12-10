<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Data\AccessDecision;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\IdentityAccess\Models\Tier;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\ShopBackofficeAccess;
use App\Models\User;

/**
 * Jedyne miejsce decyzji o dostępie i komunikatów odmowy. Odczyt, bez zapisów.
 * Kontekst: `tank_count` (TankAdd), `reminder_count` (Reminders), `assistant_daily_count` (AssistantQuery), `shop_id` (ShopBackofficeRead, ShopBackofficeWrite).
 */
class ResolveAccess
{
    private const RANK = ['drop' => 0, 'tank' => 1, 'fishroom' => 2];

    public function __construct(
        private Settings $settings,
        private ?ShopBackofficeAccess $shopBackoffice = null,
    ) {}

    /** @param array<string, mixed> $context */
    public function handle(?User $actor, Feature $feature, array $context = []): AccessDecision
    {
        $tier = $actor?->tier() ?? Tier::Drop;
        $deny = fn (string $reason, string $message) => new AccessDecision(false, $tier, $reason, $message);
        $allow = fn (string $reason) => new AccessDecision(true, $tier, $reason);

        if ($feature === Feature::DeleteAccount && $actor?->is_admin) {
            return $deny('admin_account', 'Konto administratora może usunąć tylko operator serwisu.');
        }
        if ($actor?->isSuspended()) {
            return $deny('suspended', 'Konto jest zawieszone. Skontaktuj się z administratorem.');
        }
        if ($actor?->is_admin) {
            return $allow('admin');
        }

        $login = 'Ta funkcja wymaga zalogowania. Załóż bezpłatne konto Tank.';

        switch ($feature) {
            case Feature::AdminPanel:
            case Feature::CatalogSpecEdit:
            case Feature::KnowledgeBaseEdit:
                return $deny('not_admin', 'Brak uprawnień administratora.');
            case Feature::ShopPanel:
                return $actor?->isShopMember() ? $allow('shop_member')
                    : $deny('not_shop', $actor ? 'Panel sklepu jest dostępny po zatwierdzeniu zgłoszenia sklepu lub dodaniu do zespołu sklepu.' : $login);
            case Feature::ShopBackofficeRead:
            case Feature::ShopBackofficeWrite:
                if (! $actor?->isShopMember()) {
                    return $deny('not_shop', $actor ? 'Panel sklepu jest dostępny po zatwierdzeniu zgłoszenia sklepu lub dodaniu do zespołu sklepu.' : $login);
                }
                $shopId = isset($context['shop_id']) && is_numeric($context['shop_id']) ? (int) $context['shop_id'] : 0;
                if ($shopId <= 0) {
                    return $deny('shop_required', 'Wskaż sklep, aby sprawdzić dostęp do modułu magazynu.');
                }

                $shopDecision = ($this->shopBackoffice ?? app(ShopBackofficeAccess::class))
                    ->decide($actor, $shopId, $feature === Feature::ShopBackofficeWrite);

                return new AccessDecision($shopDecision->allowed, $tier, $shopDecision->reason, $shopDecision->message);
            case Feature::DropSelection:
                return $actor ? $deny('has_account', 'Masz konto. Skorzystaj z doboru dla swojego zbiornika.') : $allow('guest');
            default:
        }

        $min = $feature->minTier() ?? Tier::Tank;
        if ($feature === Feature::GuidedAdvisor && $this->settings->get(SettingKey::GuidedAdvisorForTank)) {
            $min = Tier::Tank;
        }
        if ($feature === Feature::CreatorOffers && $this->settings->get(SettingKey::CreatorGuestOffers)) {
            $min = Tier::Drop;
        }
        if (self::RANK[$tier->value] < self::RANK[$min->value]) {
            return $actor
                ? $deny(
                    'fishroom_required',
                    'Ta funkcja jest dostępna w planie Fishroom. Plan Pro (Fishroom) daje nielimitowane zbiorniki, pełną historię i trendy pomiarów, przypomnienia i zapasy bez limitu, dziennik, podpowiedzi oraz nielimitowane pytania Asystenta.',
                )
                : $deny('login_required', $login);
        }

        if ($feature === Feature::TankAdd) {
            $limit = $this->settings->get(SettingKey::TankLimit)[$tier->value] ?? null;
            if ($limit !== null && (int) ($context['tank_count'] ?? 0) >= (int) $limit) {
                return $deny(
                    'tank_limit',
                    "Na koncie {$tier->label()} (Free) możesz mieć maksymalnie {$limit} zbiornik(i). Plan Pro (Fishroom) znosi limit zbiorników oraz daje pełną historię i trendy pomiarów, przypomnienia i zapasy bez limitu oraz nielimitowane pytania Asystenta.",
                );
            }
        }

        if ($feature === Feature::Reminders && array_key_exists('reminder_count', $context)) {
            $limit = $this->settings->get(SettingKey::ReminderLimit)[$tier->value] ?? null;
            if ($limit !== null && (int) $context['reminder_count'] >= (int) $limit) {
                return $deny(
                    'reminder_limit',
                    "Na koncie Free możesz mieć maksymalnie {$limit} aktywne przypomnienia. Plan Pro (Fishroom) daje przypomnienia bez limitu oraz podpowiedzi z bazy wiedzy i pomiarów.",
                );
            }
        }

        if ($feature === Feature::AssistantQuery && array_key_exists('assistant_daily_count', $context)) {
            $limit = $this->settings->get(SettingKey::AssistantDailyLimit)[$tier->value] ?? null;
            if ($limit !== null && (int) $context['assistant_daily_count'] >= (int) $limit) {
                return $deny(
                    'assistant_daily_limit',
                    "Wykorzystałeś dzienny limit pytań Asystenta na koncie Free ({$limit} dziennie). Plan Pro (Fishroom) daje nielimitowane pytania Asystenta, pełną historię i trendy pomiarów oraz nielimitowane zbiorniki.",
                );
            }
        }

        return $allow($actor ? $tier->value : 'guest');
    }
}
