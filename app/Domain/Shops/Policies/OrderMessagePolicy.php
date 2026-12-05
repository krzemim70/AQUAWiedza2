<?php

namespace App\Domain\Shops\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Dostęp do wątku wiadomości zamówienia: wyłącznie klient tego zamówienia i aktywni członkowie tego sklepu. */
class OrderMessagePolicy
{
    public function __construct(
        private ResolveAccess $access,
        private Access $shops,
        private Settings $settings,
    ) {}

    public function resolveAuthorRole(User $actor, Order $order, ?OrderMessageAuthor $preferredRole = null): ?OrderMessageAuthor
    {
        if ($actor->isSuspended()) {
            return null;
        }

        $isCustomer = $order->user_id !== null
            && $order->user_id === $actor->id
            && $this->access->handle($actor, Feature::ShopCart)->allowed;
        $isShopMember = $this->shops->isMember($actor, $order->shop_id);

        return match ($preferredRole) {
            OrderMessageAuthor::Customer => $isCustomer ? OrderMessageAuthor::Customer : null,
            OrderMessageAuthor::Shop => $isShopMember ? OrderMessageAuthor::Shop : null,
            OrderMessageAuthor::System => null,
            null => $isCustomer ? OrderMessageAuthor::Customer : ($isShopMember ? OrderMessageAuthor::Shop : null),
        };
    }

    public function view(User $actor, Order $order, ?OrderMessageAuthor $preferredRole = null): Response
    {
        if ($actor->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if ($this->resolveAuthorRole($actor, $order, $preferredRole) === null) {
            return Response::denyAsNotFound();
        }

        return Response::allow();
    }

    public function markRead(User $actor, Order $order, ?OrderMessageAuthor $preferredRole = null): Response
    {
        return $this->view($actor, $order, $preferredRole);
    }

    public function send(User $actor, Order $order, ?OrderMessageAuthor $preferredRole = null): Response
    {
        $view = $this->view($actor, $order, $preferredRole);
        if ($view->denied()) {
            return $view;
        }

        if (! $order->contactVisible()) {
            return Response::deny('Wątek wiadomości został zamknięty po okresie przechowywania danych.');
        }

        if ($order->state->isFinal()) {
            /** @var array<string, mixed> $config */
            $config = (array) $this->settings->get(SettingKey::ShopOrderMessages);
            $days = (int) ($config['after_finish_days'] ?? 14);
            $finishedAt = $order->finished_at ?? $order->created_at;

            if ($days <= 0) {
                return Response::deny('Dla zakończonego zamówienia wątek wiadomości jest dostępny wyłącznie do odczytu.');
            }

            if ($finishedAt->copy()->addDays($days)->isPast()) {
                return Response::deny("Okno wysyłania wiadomości po zakończeniu zamówienia ({$days} dni) upłynęło. Wątek jest dostępny wyłącznie do odczytu.");
            }
        }

        return Response::allow();
    }
}
