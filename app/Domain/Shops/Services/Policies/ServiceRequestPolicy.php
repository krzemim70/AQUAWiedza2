<?php

namespace App\Domain\Shops\Services\Policies;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Uprawnienia do zgłoszeń usług, przejść stanów oraz wątku wiadomości klient-firma.
 */
class ServiceRequestPolicy
{
    public function __construct(
        private Access $access,
        private Settings $settings,
    ) {}

    public function viewAny(User $user, ?Shop $shop = null): Response
    {
        if ($shop === null) {
            return $this->allowAdmin($user);
        }

        return $this->allowShopMember($user, $shop);
    }

    public function view(User $user, ServiceRequest $request, ?ServiceRequestMessageAuthor $preferredRole = null): Response
    {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if ($preferredRole !== null) {
            return $this->resolveMessageRole($user, $request, $preferredRole) !== null
                ? Response::allow()
                : Response::denyAsNotFound();
        }

        if (Gate::forUser($user)->allows('manage-users')) {
            return Response::allow();
        }

        if ($request->user_id !== null && $request->user_id === $user->id) {
            return Response::allow();
        }

        return $this->allowShopMember($user, $request->shop);
    }

    public function decide(User $user, ServiceRequest $request): Response
    {
        $member = $this->allowShopMember($user, $request->shop);
        if ($member->denied()) {
            return $member;
        }

        if ($request->state !== ServiceRequestState::New) {
            return Response::deny('Decyzję można podjąć wyłącznie dla nowego zgłoszenia.');
        }

        return Response::allow();
    }

    public function complete(User $user, ServiceRequest $request): Response
    {
        $member = $this->allowShopMember($user, $request->shop);
        if ($member->denied()) {
            return $member;
        }

        if ($request->state !== ServiceRequestState::Accepted) {
            return Response::deny('Jako zrealizowane można oznaczyć wyłącznie przyjęte zgłoszenie.');
        }

        return Response::allow();
    }

    public function cancel(User $user, ServiceRequest $request): Response
    {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if ($request->state->isFinal()) {
            return Response::deny('Zgłoszenie jest już zakończone i nie można go anulować.');
        }

        if (Gate::forUser($user)->allows('manage-users')) {
            return Response::allow();
        }

        if ($request->user_id !== null && $request->user_id === $user->id) {
            return Response::allow();
        }

        return $this->allowShopMember($user, $request->shop);
    }

    public function resolveMessageRole(
        User $user,
        ServiceRequest $request,
        ?ServiceRequestMessageAuthor $preferredRole = null,
    ): ?ServiceRequestMessageAuthor {
        if ($user->isSuspended()) {
            return null;
        }

        $isCustomer = $request->user_id !== null && $request->user_id === $user->id;
        $isShopMember = $this->access->isMember($user, $request->shop_id)
            && $this->access->supportsServices($request->shop);

        return match ($preferredRole) {
            ServiceRequestMessageAuthor::Customer => $isCustomer ? ServiceRequestMessageAuthor::Customer : null,
            ServiceRequestMessageAuthor::Shop => $isShopMember ? ServiceRequestMessageAuthor::Shop : null,
            ServiceRequestMessageAuthor::System => null,
            null => $isCustomer
                ? ServiceRequestMessageAuthor::Customer
                : ($isShopMember ? ServiceRequestMessageAuthor::Shop : null),
        };
    }

    public function markMessagesRead(
        User $user,
        ServiceRequest $request,
        ?ServiceRequestMessageAuthor $preferredRole = null,
    ): Response {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        return $this->resolveMessageRole($user, $request, $preferredRole) !== null
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function sendMessage(
        User $user,
        ServiceRequest $request,
        ?ServiceRequestMessageAuthor $preferredRole = null,
    ): Response {
        $canView = $this->markMessagesRead($user, $request, $preferredRole);
        if ($canView->denied()) {
            return $canView;
        }

        if ($request->user_id === null) {
            return Response::deny('Zgłoszenie wysłał gość bez konta. Wątek wiadomości w serwisie jest dostępny tylko dla zalogowanych klientów; skontaktuj się bezpośrednio.');
        }

        if (! $request->contactVisible()) {
            return Response::deny('Wątek wiadomości został zamknięty po okresie przechowywania danych.');
        }

        if ($request->state->isFinal()) {
            /** @var array<string, mixed> $config */
            $config = (array) $this->settings->get(SettingKey::ServiceRequests);
            $days = (int) ($config['messages_after_finish_days'] ?? 14);
            $finishedAt = $request->finished_at ?? $request->created_at;

            if ($days <= 0) {
                return Response::deny('Dla zakończonego zgłoszenia wątek wiadomości jest dostępny wyłącznie do odczytu.');
            }

            if ($finishedAt->copy()->addDays($days)->isPast()) {
                return Response::deny("Okno wysyłania wiadomości po zakończeniu zgłoszenia ({$days} dni) upłynęło. Wątek jest dostępny wyłącznie do odczytu.");
            }
        }

        return Response::allow();
    }

    public function delete(User $user, ServiceRequest $request): bool
    {
        return false;
    }

    private function allowShopMember(User $user, Shop $shop): Response
    {
        if ($user->isSuspended()) {
            return Response::deny('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        if (! $this->access->isMember($user, $shop->id)) {
            return Response::deny('Brak dostępu do tej firmy.');
        }

        if (! $this->access->supportsServices($shop)) {
            return Response::deny('Ten profil nie obsługuje ofert usług. Włącz usługi w danych firmy.');
        }

        return Response::allow();
    }

    private function allowAdmin(User $user): Response
    {
        return Gate::forUser($user)->allows('manage-users')
            ? Response::allow()
            : Response::deny('Brak uprawnień do podglądu zgłoszeń usług.');
    }
}
