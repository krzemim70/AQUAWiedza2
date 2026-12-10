<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Topic;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Data\OrderMessageData;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\OrderMessage;
use App\Domain\Shops\Models\OrderMessageAuthor;
use App\Domain\Shops\Notifications\OrderMessageNotice;
use App\Domain\Shops\Orders;
use App\Domain\Shops\Policies\OrderMessagePolicy;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Zapisuje wiadomość w wątku zamówienia (klient lub członek sklepu), egzekwuje limit długości, okno po zakończeniu,
 * limit wysyłki oraz zbiorcze powiadomienia (e-mail i push) nie częściej niż co X minut na wątek.
 */
class SendOrderMessage
{
    public function __construct(
        private Orders $orders,
        private OrderMessagePolicy $policy,
        private Settings $settings,
    ) {}

    public function handle(User $actor, Order $order, OrderMessageData $data, ?OrderMessageAuthor $asRole = null): OrderMessage
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ShopOrderMessages);
        $maxLength = (int) ($config['max_length'] ?? 1000);
        $rateLimitMax = (int) ($config['rate_limit_max'] ?? 20);
        $rateLimitWindowMinutes = (int) ($config['rate_limit_window_minutes'] ?? 60);
        $throttleMinutes = (int) ($config['notify_throttle_minutes'] ?? 15);

        $body = trim(str_replace(["\r\n", "\r"], "\n", $data->body));

        Validator::make(['body' => $body], [
            'body' => ['required', 'string', 'max:'.$maxLength],
        ], [
            'body.required' => 'Wpisz treść wiadomości.',
            'body.max' => 'Wiadomość może mieć najwyżej :max znaków.',
        ])->validate();

        return DB::transaction(function () use ($actor, $order, $asRole, $body, $rateLimitMax, $rateLimitWindowMinutes, $throttleMinutes): OrderMessage {
            $order = $this->orders->lock($order);
            $this->policy->send($actor, $order, $asRole)->authorize();

            $authorRole = $this->policy->resolveAuthorRole($actor, $order, $asRole);
            if ($authorRole === null) {
                throw new AuthorizationException('Brak dostępu do wiadomości tego zamówienia.');
            }

            $windowStart = now()->subMinutes($rateLimitWindowMinutes);
            $recentCount = OrderMessage::query()
                ->where('author_id', $actor->id)
                ->where('created_at', '>=', $windowStart)
                ->count();

            if ($recentCount >= $rateLimitMax) {
                throw ValidationException::withMessages([
                    'body' => "Przekroczono limit wysyłki wiadomości ({$rateLimitMax} w ciągu {$rateLimitWindowMinutes} min). Spróbuj ponownie później.",
                ]);
            }

            $message = OrderMessage::create([
                'order_id' => $order->id,
                'shop_id' => $order->shop_id,
                'author_role' => $authorRole,
                'author_id' => $actor->id,
                'body' => $body,
                'read_at' => null,
            ]);

            $recipientSide = $authorRole === OrderMessageAuthor::Customer ? 'shop' : 'customer';
            if ($this->claimNotificationSlot($order->id, $recipientSide, $throttleMinutes)) {
                $orderId = $order->id;
                DB::afterCommit(function () use ($orderId, $recipientSide): void {
                    $this->dispatchNotifications($orderId, $recipientSide);
                });
            }

            return $message;
        });
    }

    public function sendSystem(Order $order, string $body): OrderMessage
    {
        $clean = trim(str_replace(["\r\n", "\r"], "\n", $body));

        return OrderMessage::create([
            'order_id' => $order->id,
            'shop_id' => $order->shop_id,
            'author_role' => OrderMessageAuthor::System,
            'author_id' => null,
            'body' => $clean,
            'read_at' => null,
        ]);
    }

    private function claimNotificationSlot(int $orderId, string $recipientSide, int $throttleMinutes): bool
    {
        $now = now();
        $existing = DB::table('shop_order_message_notices')
            ->where('order_id', $orderId)
            ->where('recipient_side', $recipientSide)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $lastNotifiedAt = Carbon::parse((string) $existing->last_notified_at);
            if ($lastNotifiedAt->copy()->addMinutes($throttleMinutes)->isFuture()) {
                return false;
            }

            DB::table('shop_order_message_notices')
                ->where('order_id', $orderId)
                ->where('recipient_side', $recipientSide)
                ->update(['last_notified_at' => $now]);

            return true;
        }

        DB::table('shop_order_message_notices')->insert([
            'order_id' => $orderId,
            'recipient_side' => $recipientSide,
            'last_notified_at' => $now,
        ]);

        return true;
    }

    private function dispatchNotifications(int $orderId, string $recipientSide): void
    {
        $order = Order::with(['shop', 'customer'])->find($orderId);
        if ($order === null || ! $order->contactVisible()) {
            return;
        }

        /** @var list<User> $recipients */
        $recipients = $recipientSide === 'shop'
            ? User::whereNull('suspended_at')
                ->whereIn('id', Member::where('shop_id', $order->shop_id)->pluck('user_id'))
                ->get()
                ->all()
            : ($order->customer instanceof User && ! $order->customer->isSuspended() ? [$order->customer] : []);

        if ($recipients === []) {
            return;
        }

        $gate = app(NotificationGate::class);
        $notice = new OrderMessageNotice($order, $recipientSide);
        foreach ($recipients as $recipient) {
            $gate->send($recipient, $notice, Topic::OrderMessages, allowPushOnly: true);
        }
    }
}
