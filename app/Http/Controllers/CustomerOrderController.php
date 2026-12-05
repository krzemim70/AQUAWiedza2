<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Actions\AcceptOrderAdjustment;
use App\Domain\Shops\Actions\CloseOrder;
use App\Domain\Shops\Actions\CreatePaymentIntent;
use App\Domain\Shops\Actions\MarkOrderMessagesRead;
use App\Domain\Shops\Actions\ReorderOrder;
use App\Domain\Shops\Contracts\MerchantVerification;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\PaymentMode;
use App\Domain\Shops\OnlinePayments;
use App\Domain\Shops\OrderMessages;
use App\Domain\Shops\Policies\OrderMessagePolicy;
use App\Domain\Shops\Policies\ReviewPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** „Moje zamówienia”: lista i szczegóły własnych zamówień; klient może wycofać nowe lub korygowane zamówienie oraz zaakceptować korektę. */
class CustomerOrderController
{
    public function index(Request $request, OrderMessages $orderMessages): View
    {
        $orders = Order::with('shop')->where('user_id', $request->user()->id)->latest('id')->get();
        $orderIds = array_values(array_map('intval', $orders->pluck('id')->all()));
        $unreadByOrder = $orderMessages->unreadCountsByOrderForCustomer($request->user()->id, $orderIds);

        return view('orders.index', [
            'orders' => $orders,
            'unreadByOrder' => $unreadByOrder,
            'totalUnreadMessages' => array_sum($unreadByOrder),
        ]);
    }

    public function show(
        Request $request,
        ReviewPolicy $reviews,
        MerchantVerification $merchants,
        OrderMessagePolicy $messagePolicy,
        MarkOrderMessagesRead $markRead,
        OrderMessages $orderMessages,
        int $order,
    ): View {
        $order = Order::with(['shop', 'location', 'contact', 'items', 'events', 'invoice', 'refunds', 'messages'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($order);

        $markRead->handle($request->user(), $order, OrderMessageAuthor::Customer);
        $order->load('messages');

        $canPayOnline = OnlinePayments::isAvailable()
            && $order->payment_mode === PaymentMode::Online
            && $order->state === OrderState::Confirmed
            && $order->paid_grosze === 0
            && ($merchants->verifiedByShopIds([$order->shop_id])[$order->shop_id] ?? false);

        $sendMessageDecision = $messagePolicy->send($request->user(), $order, OrderMessageAuthor::Customer);

        return view('orders.show', [
            'order' => $order,
            'canReview' => $reviews->submit($request->user(), $order)->allowed(),
            'canPayOnline' => $canPayOnline,
            'canSendMessage' => $sendMessageDecision->allowed(),
            'sendMessageReason' => $sendMessageDecision->message(),
            'messageMaxLength' => $orderMessages->maxLength(),
        ]);
    }

    public function pay(Request $request, CreatePaymentIntent $createIntent, int $order): RedirectResponse
    {
        $orderModel = Order::where('user_id', $request->user()->id)->findOrFail($order);
        $provider = OnlinePayments::driver();

        $intent = $createIntent->handle(
            actor: $request->user(),
            orders: [$orderModel],
            idempotencyKey: 'pay-order-'.$orderModel->id.'-'.Str::lower(Str::random(16)),
            returnUrl: route('orders.show', $orderModel->id),
            notifyUrl: route('payments.webhook', ['provider' => $provider]),
        );

        if ($intent->redirect_url !== null) {
            return redirect()->to($intent->redirect_url);
        }

        return redirect()->route('orders.show', $orderModel->id)
            ->with('status', 'Utworzono intencję płatności online.');
    }

    public function acceptAdjustment(Request $request, AcceptOrderAdjustment $accept, int $order): RedirectResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($order);
        $accept->handle($request->user(), $order);

        return redirect()->route('orders.show', $order->id)->with('status', 'Korekta ilości została zaakceptowana. Zamówienie jest potwierdzone.');
    }

    public function close(Request $request, CloseOrder $close, int $order): RedirectResponse
    {
        $order = Order::where('user_id', $request->user()->id)->findOrFail($order);
        $reason = $order->state === OrderState::AwaitingCustomer
            ? 'Rezygnacja klienta po propozycji korekty ilości'
            : 'Wycofane przez klienta';
        $close->handle($request->user(), $order, $reason);

        return redirect()->route('orders.show', $order->id)->with('status', 'Zamówienie wycofane.');
    }

    public function reorder(Request $request, ReorderOrder $reorder, int $order): RedirectResponse
    {
        $result = $reorder->handle($request->user(), $order);

        if ($result->addedCount === 0) {
            $issues = $result->issues();

            return redirect()->route('orders.show', $order)
                ->withErrors(['reorder' => $issues !== [] ? implode(' ', $issues) : 'Żadna z pozycji zamówienia nie jest obecnie dostępna.']);
        }

        $redirect = redirect()->route('cart.show')->with('status', 'Dodano dostępne pozycje z zamówienia do koszyka.');

        if ($result->issues() !== []) {
            $redirect->with('reorder_notices', $result->issues());
        }

        return $redirect;
    }
}
