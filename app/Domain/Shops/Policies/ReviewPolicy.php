<?php

namespace App\Domain\Shops\Policies;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\Review;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ReviewPolicy
{
    public function __construct(private ResolveAccess $access, private Settings $settings) {}

    public function submit(User $actor, Order $order): Response
    {
        $decision = $this->access->handle($actor, Feature::ShopCart);
        if (! $decision->allowed) {
            return Response::deny($decision->message);
        }

        if ($order->user_id !== $actor->id) {
            return Response::denyAsNotFound();
        }

        if ($order->state !== OrderState::PickedUp) {
            return Response::deny('Opinię można dodać po odbiorze zamówienia.');
        }

        $pickup = $order->events()
            ->whereIn('from_state', [OrderState::Ready->value, OrderState::Shipped->value])
            ->where('to_state', OrderState::PickedUp)
            ->first();
        if ($pickup === null || $pickup->occurred_at->isFuture()) {
            return Response::deny('Brak potwierdzonej daty odbioru.');
        }

        $days = (int) $this->settings->get(SettingKey::ShopReviews)['window_days'];
        if ($pickup->occurred_at->addDays($days)->isPast()) {
            return Response::deny('Termin dodania opinii upłynął.');
        }

        return Review::where('order_id', $order->id)->exists()
            ? Response::deny('To zamówienie ma już opinię.')
            : Response::allow();
    }

    /** Opinię o firmie wystawia zalogowany klient po zrealizowanej usłudze (goście nie mogą), w oknie z ustawień. */
    public function submitService(User $actor, ServiceRequest $request): Response
    {
        $decision = $this->access->handle($actor, Feature::ShopCart);
        if (! $decision->allowed) {
            return Response::deny($decision->message);
        }

        if ($request->user_id !== $actor->id) {
            return Response::denyAsNotFound();
        }

        if ($request->state !== ServiceRequestState::Completed || $request->finished_at === null) {
            return Response::deny('Opinię można dodać po zrealizowaniu usługi.');
        }

        $days = (int) $this->settings->get(SettingKey::ShopReviews)['window_days'];
        if ($request->finished_at->addDays($days)->isPast()) {
            return Response::deny('Termin dodania opinii upłynął.');
        }

        return Review::where('service_request_id', $request->id)->exists()
            ? Response::deny('To zgłoszenie ma już opinię.')
            : Response::allow();
    }
}
