<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\Shops\LocalDelivery;
use App\Domain\Shops\Models\Order;
use App\Domain\Shops\Models\PaymentMode;
use App\Models\User;
use App\Notifications\QueuedMail;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class OrderNotice extends Notification implements ShouldQueueAfterCommit
{
    use QueuedMail, SerializesModels;

    public function __construct(#[WithoutRelations] public Order $order, public string $kind) {}

    public function isForShop(): bool
    {
        return in_array($this->kind, ['submitted', 'adjustment_accepted', 'paid_in_stock'], true);
    }

    /** Pilne powiadomienia o zamówieniu omijają ciszę nocną; niepilne są opóźniane do jej końca. */
    public function isUrgent(): bool
    {
        return in_array($this->kind, [
            'submitted',
            'paid',
            'paid_in_stock',
            'confirmed',
            'adjusted',
            'cancelled_by_shop',
            'late_payment_refunded',
        ], true);
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        if ($this->isForShop()) {
            return $this->order->shop->members()->where('user_id', $notifiable->id)->exists();
        }

        return $this->order->user_id === $notifiable->id && $this->order->contactVisible();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $o = $this->order;
        $o->loadMissing(['shop', 'location', 'contact']);
        $mail = new MailMessage;
        $orderUrl = route('orders.show', $o->id);
        $amount = number_format($o->total_grosze / 100, 2, ',', ' ').' zł';
        $deliveryLines = $this->deliveryLines($o);
        $shippingSummaryLines = $this->shippingLines($o, includeAddress: false);
        $shippingCustomerLines = $this->shippingLines($o, includeAddress: true);

        return match ($this->kind) {
            'submitted' => $mail->subject('Nowe zamówienie do rozpatrzenia')
                ->line("W sklepie {$o->shop->name} czeka nowe zamówienie nr {$o->id}.")
                ->lines($deliveryLines)
                ->lines($shippingSummaryLines)
                ->action('Rozpatrz zamówienie', $this->shopOrderUrl()),
            'paid_in_stock' => $mail->subject('Nowe opłacone zamówienie „Na stanie”')
                ->line("W sklepie {$o->shop->name} zostało opłacone zamówienie „Na stanie” {$o->ean13} na kwotę {$amount}.")
                ->line(match (true) {
                    $o->isShipping() => 'Towar został automatycznie zarezerwowany w magazynie. Przygotuj przesyłkę do wysyłki kurierskiej.',
                    $o->isDelivery() => 'Towar został automatycznie zarezerwowany w magazynie. Przygotuj zamówienie do dowozu lokalnego.',
                    default => 'Towar został automatycznie zarezerwowany w magazynie. Przygotuj zamówienie do odbioru osobistego.',
                })
                ->lines($deliveryLines)
                ->lines($shippingSummaryLines)
                ->action('Przygotuj zamówienie', $this->shopOrderUrl()),
            'paid' => $mail->subject('Płatność online potwierdzona')
                ->line("Otrzymaliśmy płatność {$amount} za zamówienie {$o->ean13} w sklepie {$o->shop->name}.")
                ->line(match (true) {
                    $o->isShipping() => 'Sklep otrzymał informację o konieczności przygotowania towaru do wysyłki kurierskiej. Powiadomimy Cię po nadaniu przesyłki.',
                    $o->isDelivery() => 'Sklep otrzymał informację o konieczności przygotowania towaru do dowozu lokalnego.',
                    default => 'Sklep otrzymał informację o konieczności przygotowania towaru. Powiadomimy Cię, gdy zamówienie będzie gotowe do odbioru.',
                })
                ->lines($deliveryLines)
                ->lines($shippingCustomerLines)
                ->action('Zobacz zamówienie', $orderUrl),
            'cancelled_by_shop' => $mail->subject('Zamówienie „Na stanie” zostało anulowane, zlecono zwrot')
                ->line("Sklep {$o->shop->name} anulował opłacone zamówienie {$o->ean13}.")
                ->line('Powód: '.($o->note ?? ($o->cancel_reason_code?->label() ?? 'brak danych')))
                ->line("Zlecono automatyczny zwrot 100% wpłaconej kwoty ({$amount}) tą samą metodą płatności.")
                ->action('Zobacz zamówienie', $orderUrl),
            'late_payment_refunded' => $mail->subject('Spóźniona wpłata: zlecono automatyczny zwrot')
                ->line("Wpłata {$amount} za zamówienie {$o->ean13} w sklepie {$o->shop->name} dotarła po wygaśnięciu rezerwacji.")
                ->line('Zamówienie pozostaje zamknięte, a cała wpłacona kwota została skierowana do automatycznego zwrotu.')
                ->action('Zobacz zamówienie', $orderUrl),
            'adjustment_accepted' => $mail->subject('Korekta ilości zaakceptowana')
                ->line("Zaakceptowano zaproponowaną zmianę ilości w zamówieniu {$o->ean13}.")
                ->lines($deliveryLines)
                ->lines($shippingSummaryLines)
                ->action('Zobacz zamówienie w panelu sklepu', $this->shopOrderUrl()),
            'confirmed' => $mail->subject('Zamówienie potwierdzone')
                ->line("Sklep {$o->shop->name} potwierdził Twoje zamówienie.")
                ->lines($o->payment_mode === PaymentMode::AtPickup ? [
                    "Kwota do zapłaty w sklepie przy odbiorze: {$amount}.",
                    "Numer zamówienia (EAN-13): {$o->ean13}.",
                ] : [
                    "Kwota do zapłaty: {$amount}.",
                    "Wpisz {$o->ean13} w tytule przelewu. Dane do wpłaty znajdziesz w zamówieniu.",
                ])
                ->lines($deliveryLines)
                ->lines($shippingCustomerLines)
                ->action('Zobacz zamówienie', $orderUrl),
            'adjusted' => $mail->subject('Sklep proponuje zmianę ilości')
                ->line("Sklep {$o->shop->name} proponuje zmianę ilości w Twoim zamówieniu.")
                ->line("Powód korekty: {$o->adjustment_reason}")
                ->lines($o->customer_due_at === null ? [] : ['Termin akceptacji korekty: '.$this->formatDeadline($o->customer_due_at).'.'])
                ->action('Zobacz zamówienie', $orderUrl),
            'rejected' => $mail->subject('Zamówienie odrzucone')
                ->line("Sklep {$o->shop->name} odrzucił Twoje zamówienie (numer sprawy {$o->ean13}).")
                ->line('Powód: '.($o->rejection_code === 'inne' ? $o->note : (Order::REJECTION_CODES[$o->rejection_code] ?? 'brak danych')))
                ->action('Zobacz zamówienie', $orderUrl),
            'ready' => $o->isDelivery()
                ? $mail->subject('Zamówienie gotowe do dowozu')
                    ->line("Twoje zamówienie {$o->ean13} jest gotowe do dowozu lokalnego.")
                    ->lines($deliveryLines)
                    ->action('Zobacz zamówienie', $orderUrl)
                : $mail->subject('Zamówienie gotowe do odbioru')
                    ->line("Twoje zamówienie {$o->ean13} jest gotowe do odbioru.")
                    ->line("Miejsce odbioru: {$o->location->name}, {$o->location->address}, {$o->location->city}.")
                    ->line('Godziny otwarcia: '.($o->location->opening_hours ?: 'brak danych'))
                    ->lines($o->pickup_due_at === null ? [] : ['Termin odbioru: '.$this->formatDeadline($o->pickup_due_at).'.'])
                    ->action('Zobacz zamówienie', $orderUrl),
            'shipped' => $mail->subject('Zamówienie zostało wysłane')
                ->line("Sklep {$o->shop->name} nadał przesyłkę dla zamówienia {$o->ean13}.")
                ->lines($shippingCustomerLines)
                ->action('Zobacz zamówienie', $orderUrl),
            'expired' => $mail->subject('Zamówienie wygasło')
                ->line("Zamówienie nr {$o->id} wygasło i zostało zamknięte.")
                ->line($o->note ?? 'Upłynął termin realizacji zamówienia.')
                ->action('Zobacz zamówienie', $orderUrl),
            default => throw new InvalidArgumentException('Nieznany rodzaj powiadomienia o zamówieniu.'),
        };
    }

    /** @return list<string> */
    private function deliveryLines(Order $order): array
    {
        if (! $order->isDelivery()) {
            return [];
        }

        $lines = ['Metoda realizacji: Dowóz lokalny.'];
        if ($order->contactVisible() && $order->contact !== null) {
            $address = $order->contact->formattedDeliveryAddress();
            if ($address !== null) {
                $distanceSuffix = $order->contact->delivery_distance_km !== null
                    ? ' (odległość: '.LocalDelivery::formatKm($order->contact->delivery_distance_km).' km)'
                    : '';
                $lines[] = "Adres dostawy: {$address}{$distanceSuffix}.";
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private function shippingLines(Order $order, bool $includeAddress): array
    {
        if (! $order->isShipping()) {
            return [];
        }

        $methodSuffix = $order->shipping_method_name !== null && $order->shipping_method_name !== ''
            ? " ({$order->shipping_method_name})"
            : '';
        $lines = ["Metoda realizacji: Wysyłka kurierska{$methodSuffix}."];

        if ($order->shipping_carrier !== null && $order->shipping_carrier !== '') {
            $lines[] = "Przewoźnik: {$order->shipping_carrier}.";
        }
        if ($order->tracking_number !== null && $order->tracking_number !== '') {
            $lines[] = "Numer przesyłki: {$order->tracking_number}.";
        }

        if ($includeAddress && $order->contactVisible() && $order->contact !== null) {
            $address = $order->contact->formattedShippingAddress();
            if ($address !== null) {
                $recipient = trim((string) ($order->contact->shipping_recipient_name ?? ''));
                $lines[] = $recipient !== ''
                    ? "Adres dostawy: {$recipient}, {$address}."
                    : "Adres dostawy: {$address}.";
            }
        }

        return $lines;
    }

    private function shopOrderUrl(): string
    {
        return route('filament.shop.resources.zamowienia.view', ['tenant' => $this->order->shop_id, 'record' => $this->order->id]);
    }

    private function formatDeadline(Carbon $deadline): string
    {
        return $deadline->copy()->timezone(config('app.display_timezone'))->format('d.m.Y H:i');
    }
}
