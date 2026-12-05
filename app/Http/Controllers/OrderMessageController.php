<?php

namespace App\Http\Controllers;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Actions\SaveNotificationPreference;
use App\Domain\Notifications\Topic;
use App\Domain\Shops\Actions\SendOrderMessage;
use App\Domain\Shops\Data\OrderMessageData;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessageAuthor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Wysyłanie wiadomości przez klienta w zamówieniu oraz zapis preferencji powiadomień o wiadomościach. */
class OrderMessageController
{
    public function store(Request $request, int $order, SendOrderMessage $send): RedirectResponse
    {
        $orderModel = Order::findOrFail($order);

        $data = $request->validate([
            'body' => ['required', 'string'],
        ], [
            'body.required' => 'Wpisz treść wiadomości.',
            'body.string' => 'Wpisz treść wiadomości jako tekst.',
        ]);

        $send->handle(
            $request->user(),
            $orderModel,
            new OrderMessageData((string) $data['body']),
            OrderMessageAuthor::Customer,
        );

        return redirect(route('orders.show', $orderModel->id).'#wiadomosci')
            ->with('status', 'Wiadomość została wysłana.');
    }

    public function updatePreferences(
        Request $request,
        SaveNotificationPreference $save,
        ResolveAccess $access,
    ): RedirectResponse {
        $request->validate([
            'order_messages_email' => ['required', 'boolean'],
            'order_messages_push' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $email = $request->boolean('order_messages_email');
        $push = $access->handle($user, Feature::PushNotifications)->allowed && $request->has('order_messages_push')
            ? $request->boolean('order_messages_push')
            : null;

        $save->handle($user, Topic::OrderMessages, email: $email, push: $push);

        return to_route('account')->with('status', 'Zapisano ustawienia powiadomień o wiadomościach w zamówieniach.');
    }
}
