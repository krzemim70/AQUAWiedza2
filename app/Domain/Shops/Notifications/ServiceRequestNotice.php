<?php

namespace App\Domain\Shops\Notifications;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\PushSubscriptions;
use App\Domain\Notifications\Contracts\WebPushNotification;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Powiadomienie o zdarzeniach i wiadomościach w zgłoszeniu usługi (e-mail i/lub Web Push wg preferencji).
 * Powiadomienia do firmy i o wiadomościach nie ujawniają danych osobowych klienta ani treści wiadomości.
 */
class ServiceRequestNotice extends Notification implements ShouldQueueAfterCommit, WebPushNotification
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        #[WithoutRelations] public ServiceRequest $serviceRequest,
        public string $kind,
        public string $recipientSide,
    ) {}

    public function dispatchTo(User $recipient, bool $countsTowardsDailyLimit = true): bool
    {
        return app(NotificationGate::class)
            ->send(
                $recipient,
                $this,
                Topic::ServiceRequests,
                allowPushOnly: true,
                countsTowardsDailyLimit: $countsTowardsDailyLimit,
            )
            ->isDispatched();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return $this->recipientSide === 'guest' && $this->isGuestKind() ? ['mail'] : [];
        }

        if (! $notifiable instanceof User) {
            return [];
        }

        $preferences = app(Preferences::class);
        $channels = [];

        if ($preferences->allowsEmail($notifiable->id, Topic::ServiceRequests)) {
            $channels[] = 'mail';
        }

        /** @var array<string, mixed> $pushConfig */
        $pushConfig = (array) app(Settings::class)->get(SettingKey::PushNotifications);
        if (
            (bool) ($pushConfig['enabled'] ?? false)
            && app(ResolveAccess::class)->handle($notifiable, Feature::PushNotifications)->allowed
            && $preferences->allowsPush($notifiable->id, Topic::ServiceRequests)
            && app(PushSubscriptions::class)->hasAnyFor($notifiable->id)
        ) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return $channel === 'mail'
                && $this->recipientSide === 'guest'
                && $this->isGuestKind()
                && $this->serviceRequest->contactVisible();
        }

        if (! $notifiable instanceof User || $notifiable->isSuspended()) {
            return false;
        }

        if ($this->recipientSide === 'shop') {
            $authorized = $this->serviceRequest->shop->members()->withoutGlobalScopes()->where('user_id', $notifiable->id)->exists();
            if (! $authorized) {
                return false;
            }
            if ($this->kind === 'message' && ! $this->serviceRequest->contactVisible()) {
                return false;
            }
        } elseif ($this->recipientSide === 'customer') {
            if ($this->serviceRequest->user_id !== $notifiable->id || ! $this->serviceRequest->contactVisible()) {
                return false;
            }
        } else {
            return false;
        }

        $preferences = app(Preferences::class);

        if ($channel === 'mail') {
            return $preferences->allowsEmail($notifiable->id, Topic::ServiceRequests);
        }

        if ($channel === WebPushChannel::class) {
            return $preferences->allowsPush($notifiable->id, Topic::ServiceRequests);
        }

        return true;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->serviceRequest;
        $r->loadMissing('shop');
        $mail = new MailMessage;

        if ($this->recipientSide === 'shop') {
            $url = $this->shopRequestUrl();

            $mail = match ($this->kind) {
                'submitted' => $mail
                    ->subject("Nowe zgłoszenie usługi {$r->public_id}")
                    ->line("W firmie {$r->shop->name} pojawiło się nowe zgłoszenie usługi: {$r->service_title} ({$r->public_id}).")
                    ->line('Otwórz zgłoszenie w panelu sklepu, aby zobaczyć szczegóły i podjąć decyzję.')
                    ->action('Otwórz zgłoszenie w panelu sklepu', $url),
                'cancelled_by_customer' => $mail
                    ->subject("Zgłoszenie usługi {$r->public_id} zostało anulowane")
                    ->line("Klient anulował zgłoszenie usługi {$r->service_title} ({$r->public_id}) w firmie {$r->shop->name}.")
                    ->action('Zobacz zgłoszenie w panelu sklepu', $url),
                'message' => $mail
                    ->subject("Nowa wiadomość w zgłoszeniu {$r->public_id}")
                    ->line("Klient wysłał nową wiadomość dotyczącą zgłoszenia usługi {$r->service_title} ({$r->public_id}) w firmie {$r->shop->name}.")
                    ->line('Otwórz zgłoszenie w panelu sklepu, aby przeczytać wiadomość i odpowiedzieć.')
                    ->action('Otwórz zgłoszenie w panelu sklepu', $url),
                default => throw new InvalidArgumentException('Nieznany rodzaj powiadomienia usługi dla firmy.'),
            };

            return NotificationLinks::applyFooter($mail, $notifiable, Topic::ServiceRequests);
        }

        $isCustomer = $this->recipientSide === 'customer';
        $customerUrl = $isCustomer ? route('account.service-requests.show', $r->id) : null;

        $mail = match ($this->kind) {
            'submitted_confirmation' => $mail
                ->subject("Potwierdzenie zgłoszenia usługi {$r->public_id}")
                ->line("Twoje zgłoszenie usługi „{$r->service_title}” ({$r->public_id}) zostało przekazane do firmy {$r->shop->name}.")
                ->line($isCustomer
                    ? 'Status zgłoszenia oraz wiadomości z usługodawcą możesz śledzić na swoim koncie.'
                    : 'Firma skontaktuje się z Tobą bezpośrednio na podany adres e-mail lub numer telefonu.'),
            'accepted' => $mail
                ->subject("Zgłoszenie usługi {$r->public_id} zostało przyjęte")
                ->line("Firma {$r->shop->name} przyjęła Twoje zgłoszenie usługi „{$r->service_title}” ({$r->public_id}).")
                ->line($isCustomer
                    ? 'Szczegóły terminu i realizacji możesz ustalić w wątku wiadomości.'
                    : 'Firma skontaktuje się z Tobą w sprawie szczegółów realizacji.'),
            'rejected' => $mail
                ->subject("Zgłoszenie usługi {$r->public_id} zostało odrzucone")
                ->line("Firma {$r->shop->name} odrzuciła Twoje zgłoszenie usługi „{$r->service_title}” ({$r->public_id}).")
                ->lines($r->contactVisible() && filled($r->rejection_reason) ? ["Powód: {$r->rejection_reason}"] : []),
            'completed' => $mail
                ->subject("Usługa {$r->public_id} została oznaczona jako zrealizowana")
                ->line("Firma {$r->shop->name} oznaczyła usługę „{$r->service_title}” ({$r->public_id}) jako zrealizowaną."),
            'cancelled_by_shop' => $mail
                ->subject("Zgłoszenie usługi {$r->public_id} zostało anulowane")
                ->line("Zgłoszenie usługi „{$r->service_title}” ({$r->public_id}) w firmie {$r->shop->name} zostało anulowane.")
                ->lines($r->contactVisible() && filled($r->cancellation_reason) ? ["Powód: {$r->cancellation_reason}"] : []),
            'message' => $mail
                ->subject("Nowa wiadomość w zgłoszeniu usługi {$r->public_id}")
                ->line("Firma {$r->shop->name} wysłała nową wiadomość w zgłoszeniu usługi „{$r->service_title}” ({$r->public_id}).")
                ->line('Otwórz zgłoszenie na swoim koncie, aby przeczytać wiadomość i odpowiedzieć.'),
            default => throw new InvalidArgumentException('Nieznany rodzaj powiadomienia o zgłoszeniu usługi.'),
        };

        if ($customerUrl !== null) {
            $mail->action('Zobacz zgłoszenie', $customerUrl);
        }

        return NotificationLinks::applyFooter($mail, $notifiable, Topic::ServiceRequests);
    }

    public function toWebPush(User $notifiable): ?PushPayload
    {
        $r = $this->serviceRequest;
        $r->loadMissing('shop');

        if ($this->recipientSide === 'shop') {
            $url = route('filament.shop.resources.zgloszenia-uslug.view', [
                'tenant' => $r->shop_id,
                'record' => $r->id,
            ], false);

            return match ($this->kind) {
                'submitted' => new PushPayload(
                    title: "Nowe zgłoszenie usługi {$r->public_id}",
                    body: "Usługa: {$r->service_title}. Otwórz panel sklepu.",
                    url: $url,
                    tag: 'srv-req-shop-new-'.$r->id,
                ),
                'cancelled_by_customer' => new PushPayload(
                    title: "Anulowano zgłoszenie {$r->public_id}",
                    body: 'Klient anulował zgłoszenie usługi.',
                    url: $url,
                    tag: 'srv-req-shop-cancel-'.$r->id,
                ),
                'message' => new PushPayload(
                    title: "Nowa wiadomość: zgłoszenie {$r->public_id}",
                    body: 'Klient wysłał wiadomość w wątku zgłoszenia usługi.',
                    url: $url,
                    tag: 'srv-req-msg-shop-'.$r->id,
                ),
                default => null,
            };
        }

        if ($this->recipientSide !== 'customer') {
            return null;
        }

        $url = route('account.service-requests.show', $r->id, false);

        return match ($this->kind) {
            'submitted_confirmation' => new PushPayload(
                title: "Zgłoszenie wysłane: {$r->public_id}",
                body: "Przekazano zgłoszenie usługi do firmy {$r->shop->name}.",
                url: $url,
                tag: 'srv-req-cust-new-'.$r->id,
            ),
            'accepted' => new PushPayload(
                title: "Zgłoszenie przyjęte: {$r->public_id}",
                body: "Firma {$r->shop->name} przyjęła Twoje zgłoszenie usługi.",
                url: $url,
                tag: 'srv-req-cust-state-'.$r->id,
            ),
            'rejected' => new PushPayload(
                title: "Zgłoszenie odrzucone: {$r->public_id}",
                body: "Firma {$r->shop->name} odrzuciła Twoje zgłoszenie usługi.",
                url: $url,
                tag: 'srv-req-cust-state-'.$r->id,
            ),
            'completed' => new PushPayload(
                title: "Usługa zrealizowana: {$r->public_id}",
                body: "Firma {$r->shop->name} oznaczyła usługę jako zrealizowaną.",
                url: $url,
                tag: 'srv-req-cust-state-'.$r->id,
            ),
            'cancelled_by_shop' => new PushPayload(
                title: "Zgłoszenie anulowane: {$r->public_id}",
                body: "Zgłoszenie w firmie {$r->shop->name} zostało anulowane.",
                url: $url,
                tag: 'srv-req-cust-state-'.$r->id,
            ),
            'message' => new PushPayload(
                title: "Nowa wiadomość: {$r->shop->name}",
                body: "Usługodawca odpowiedział w zgłoszeniu {$r->public_id}.",
                url: $url,
                tag: 'srv-req-msg-cust-'.$r->id,
            ),
            default => null,
        };
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Wysyłka powiadomienia o zgłoszeniu usługi zakończyła się błędem.', [
            'notification' => static::class,
            'notification_id' => $this->id,
            'error_type' => $exception::class,
        ]);
    }

    private function isGuestKind(): bool
    {
        return in_array($this->kind, ['submitted_confirmation', 'accepted', 'rejected', 'completed', 'cancelled_by_shop'], true);
    }

    private function shopRequestUrl(): string
    {
        return route('filament.shop.resources.zgloszenia-uslug.view', [
            'tenant' => $this->serviceRequest->shop_id,
            'record' => $this->serviceRequest->id,
        ]);
    }
}
