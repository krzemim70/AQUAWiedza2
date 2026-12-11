<?php

namespace App\Domain\Aquarium\Notifications;

use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Notifications\Contracts\NotifiesOnSkip;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Contracts\WebPushNotification;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\ExpoPushChannel;
use App\Domain\Notifications\NotificationLinks;
use App\Domain\Notifications\Topic;
use App\Domain\Notifications\WebPushChannel;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\PublicOffer;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LowStockNotice extends Notification implements NotifiesOnSkip, ShouldQueueAfterCommit, WebPushNotification
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  list<array{
     *     supply_id: int,
     *     catalog_id?: string,
     *     episode_key?: string,
     *     tank_id: int,
     *     tank_name: string,
     *     product_name: string,
     *     days_remaining: int,
     *     offers_url: string|null,
     *     last_purchase?: array{offer_id: int, shop_name: string, price_grosze: int, purchased_at: string}|null,
     * }>  $items
     */
    public function __construct(public array $items) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        if (! $notifiable instanceof User || $notifiable->isSuspended()) {
            return [];
        }

        $preferences = app(Preferences::class);
        $channels = [];

        if ($preferences->allowsEmail($notifiable->id, Topic::LowStock)) {
            $channels[] = 'mail';
        }

        if ($preferences->allowsPush($notifiable->id, Topic::LowStock)) {
            $settings = app(Settings::class);
            $webConfig = (array) $settings->get(SettingKey::PushNotifications);
            if ((bool) ($webConfig['enabled'] ?? false)) {
                $channels[] = WebPushChannel::class;
            }

            $mobileConfig = (array) $settings->get(SettingKey::MobilePush);
            if ((bool) ($mobileConfig['enabled'] ?? false)) {
                $channels[] = ExpoPushChannel::class;
            }
        }

        return $channels;
    }

    public function shouldSend(User $notifiable, string $channel): bool
    {
        if ($notifiable->isSuspended() || $this->items === []) {
            return false;
        }

        $access = app(ResolveAccess::class);
        if (! $access->handle($notifiable, Feature::TankSupplies)->allowed) {
            return false;
        }

        if (! $this->hasStillActiveEpisode()) {
            return false;
        }

        if ($channel === 'mail') {
            return app(Preferences::class)->allowsEmail($notifiable->id, Topic::LowStock);
        }

        if ($channel === WebPushChannel::class) {
            $config = (array) app(Settings::class)->get(SettingKey::PushNotifications);
            if (! (bool) ($config['enabled'] ?? false)) {
                return false;
            }

            return $access->handle($notifiable, Feature::PushNotifications)->allowed
                && app(Preferences::class)->allowsPush($notifiable->id, Topic::LowStock);
        }

        if ($channel === ExpoPushChannel::class) {
            $config = (array) app(Settings::class)->get(SettingKey::MobilePush);
            if (! (bool) ($config['enabled'] ?? false)) {
                return false;
            }

            return $access->handle($notifiable, Feature::PushNotifications)->allowed
                && app(Preferences::class)->allowsPush($notifiable->id, Topic::LowStock);
        }

        return false;
    }

    public function handleGateSkipped(User $notifiable): void
    {
        DB::transaction(function (): void {
            foreach ($this->items as $item) {
                $episodeKey = $item['episode_key'] ?? null;
                if (! is_string($episodeKey) || $episodeKey === '') {
                    continue;
                }

                DB::table('tank_supply_low_stock_notices')
                    ->where('supply_id', $item['supply_id'])
                    ->where('episode_key', $episodeKey)
                    ->delete();

                $hasOther = DB::table('tank_supply_low_stock_notices')
                    ->where('supply_id', $item['supply_id'])
                    ->exists();
                if (! $hasOther) {
                    DB::table('tank_supplies')
                        ->where('id', $item['supply_id'])
                        ->update(['low_stock_notified_at' => null]);
                }
            }
        });
    }

    public function toMail(object $notifiable): MailMessage
    {
        $offersByCatalog = $this->liveOffersByCatalog($notifiable);
        $count = count($this->items);
        $mail = new MailMessage;

        if ($count === 1) {
            $item = $this->items[0];
            $catalogId = $this->catalogIdFor($item);
            $recordOffers = $catalogId !== null ? ($offersByCatalog[$catalogId] ?? []) : [];
            $hasLiveOffers = $this->hasAvailableOffer($recordOffers);
            $offersUrl = $hasLiveOffers && $catalogId !== null
                ? route('catalog.show', ['care', $catalogId])
                : null;
            $tankUrl = route('aquarium.tank', ['tank' => $item['tank_id'], 'karta' => 'zapasy']);

            $mail
                ->subject('Kończy się zapas: '.$item['product_name'])
                ->greeting('Szacowany niski stan zapasu ('.$item['tank_name'].')')
                ->line('Według Twojego harmonogramu zapas produktu '.$item['product_name'].' może wystarczyć jeszcze na około '.$this->daysLabel($item['days_remaining']).'. To wyłącznie szacunek, sprawdź rzeczywisty stan opakowania.');

            foreach ($this->purchaseAndOfferLines($item, $recordOffers, $offersUrl) as $line) {
                $mail->line($line);
            }

            if ($offersUrl !== null) {
                $mail
                    ->action('Zobacz aktualne oferty', $offersUrl)
                    ->line('Stan zapasu w zbiorniku: '.$tankUrl);
            } else {
                $mail->action('Zobacz zapasy zbiornika', $tankUrl);
            }
        } else {
            $mail
                ->subject("Kończą się zapasy ({$count})")
                ->greeting("Szacowany niski stan zapasów ({$count})")
                ->line('Według Twoich harmonogramów poniższe zapasy mogą wkrótce się skończyć. Podana liczba dni jest wyłącznie szacunkiem, sprawdź rzeczywisty stan:');

            foreach ($this->items as $item) {
                $catalogId = $this->catalogIdFor($item);
                $recordOffers = $catalogId !== null ? ($offersByCatalog[$catalogId] ?? []) : [];
                $offersUrl = $this->hasAvailableOffer($recordOffers) && $catalogId !== null
                    ? route('catalog.show', ['care', $catalogId])
                    : null;

                $mail->line($item['tank_name'].': '.$item['product_name'].' (szacunek: około '.$this->daysLabel($item['days_remaining']).')');
                foreach ($this->purchaseAndOfferLines($item, $recordOffers, $offersUrl) as $line) {
                    $mail->line($line);
                }
            }

            $tankIds = array_values(array_unique(array_column($this->items, 'tank_id')));
            $url = count($tankIds) === 1
                ? route('aquarium.tank', ['tank' => $tankIds[0], 'karta' => 'zapasy'])
                : route('aquarium.index');

            $mail->action('Otwórz zapasy', $url);
        }

        return NotificationLinks::applyFooter($mail, $notifiable, Topic::LowStock);
    }

    public function toWebPush(User $notifiable): ?PushPayload
    {
        if ($this->items === []) {
            return null;
        }

        if (count($this->items) === 1) {
            $item = $this->items[0];
            $catalogId = $this->catalogIdFor($item);
            $offersByCatalog = $this->liveOffersByCatalog($notifiable);
            $hasLiveOffers = $catalogId !== null && $this->hasAvailableOffer($offersByCatalog[$catalogId] ?? []);
            $offersUrl = $hasLiveOffers
                ? route('catalog.show', ['care', $catalogId], false)
                : null;

            $body = 'Szacujemy, że '.$item['product_name'].' skończy się za około '.$this->daysLabel($item['days_remaining']).'.';
            if ($offersUrl !== null) {
                $body .= ' Zobacz oferty: '.$offersUrl;
            }

            return new PushPayload(
                title: 'Kończy się zapas: '.$item['tank_name'],
                body: $body,
                url: route('aquarium.tank', ['tank' => $item['tank_id'], 'karta' => 'zapasy'], false),
                tag: 'low-stock-'.$item['supply_id'],
            );
        }

        $count = count($this->items);
        $summary = implode(', ', array_map(
            fn (array $item): string => $item['product_name'].' (około '.$this->daysLabel($item['days_remaining']).')',
            array_slice($this->items, 0, 3),
        ));
        if ($count > 3) {
            $summary .= '…';
        }

        $tankIds = array_values(array_unique(array_column($this->items, 'tank_id')));
        $url = count($tankIds) === 1
            ? route('aquarium.tank', ['tank' => $tankIds[0], 'karta' => 'zapasy'], false)
            : route('aquarium.index', [], false);

        return new PushPayload(
            title: 'Kończą się zapasy ('.$count.')',
            body: 'Szacunek: wkrótce mogą skończyć się '.$summary.'. Sprawdź stan.',
            url: $url,
            tag: 'low-stock-summary',
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Wysyłka powiadomienia o niskim stanie zapasów zakończyła się błędem.', [
            'notification' => static::class,
            'notification_id' => $this->id,
            'error_type' => $exception::class,
        ]);
    }

    private function hasStillActiveEpisode(): bool
    {
        $supplyIds = array_values(array_unique(array_column($this->items, 'supply_id')));
        if ($supplyIds === []) {
            return false;
        }

        $activeSupplies = TankSupply::query()
            ->active()
            ->whereIn('id', $supplyIds)
            ->pluck('id')
            ->all();
        if ($activeSupplies === []) {
            return false;
        }

        $activeMap = array_flip(array_map('intval', $activeSupplies));
        $lastRestocks = DB::table('tank_supply_events')
            ->whereIn('supply_id', array_keys($activeMap))
            ->where('delta_amount', '>', 0)
            ->groupBy('supply_id')
            ->selectRaw('supply_id, MAX(id) as last_id')
            ->pluck('last_id', 'supply_id')
            ->all();

        foreach ($this->items as $item) {
            $supplyId = (int) $item['supply_id'];
            if (! isset($activeMap[$supplyId])) {
                continue;
            }

            $episodeKey = $item['episode_key'] ?? null;
            if (! is_string($episodeKey) || $episodeKey === '') {
                return true;
            }

            $currentEpisodeKey = 'restock:'.(int) ($lastRestocks[$supplyId] ?? 0);
            if ($currentEpisodeKey === $episodeKey) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, list<PublicOffer>> */
    private function liveOffersByCatalog(object $notifiable): array
    {
        if (! $notifiable instanceof User || ! app(ResolveAccess::class)->handle($notifiable, Feature::PublicOffers)->allowed) {
            return [];
        }

        /** @var list<string> $catalogIds */
        $catalogIds = [];
        foreach ($this->items as $item) {
            $catalogId = $this->catalogIdFor($item);
            if ($catalogId !== null) {
                $catalogIds[] = $catalogId;
            }
        }
        $catalogIds = array_values(array_unique($catalogIds));

        return $catalogIds === [] ? [] : app(PublicOffers::class)->forRecords(Area::Care, $catalogIds);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  list<PublicOffer>  $recordOffers
     * @return list<string>
     */
    private function purchaseAndOfferLines(array $item, array $recordOffers, ?string $offersUrl): array
    {
        $lines = [];
        $lastPurchase = $item['last_purchase'] ?? null;

        if (is_array($lastPurchase) && isset($lastPurchase['offer_id'], $lastPurchase['shop_name'], $lastPurchase['price_grosze'])) {
            $lastOfferId = (int) $lastPurchase['offer_id'];
            $lastShopName = (string) $lastPurchase['shop_name'];
            $lastPriceGrosze = (int) $lastPurchase['price_grosze'];

            $matchedOffer = null;
            foreach ($recordOffers as $offer) {
                if ($offer->id === $lastOfferId && $offer->freeQty > 0) {
                    $matchedOffer = $offer;
                    break;
                }
            }

            if ($matchedOffer !== null) {
                $currentFormatted = $this->formatGrosze($matchedOffer->priceGrosze);
                $offerDirectUrl = route('offers.show', [$matchedOffer->id, PublicOffer::slugFor((string) $item['product_name'])]);
                if ($matchedOffer->priceGrosze !== $lastPriceGrosze) {
                    $oldFormatted = $this->formatGrosze($lastPriceGrosze);
                    $lines[] = "Ostatnio kupiona przez Ciebie oferta ({$lastShopName}): aktualna cena {$currentFormatted} (zmiana ceny, poprzednio {$oldFormatted}). Oferta: {$offerDirectUrl}";
                } else {
                    $lines[] = "Ostatnio kupiona przez Ciebie oferta ({$lastShopName}): aktualna cena {$currentFormatted} (cena bez zmian względem ostatniego zakupu). Oferta: {$offerDirectUrl}";
                }
            } else {
                $lines[] = "Ostatnio kupiona przez Ciebie oferta ({$lastShopName}) nie jest obecnie dostępna.";
            }
        }

        if ($offersUrl !== null) {
            $lines[] = 'Aktualne oferty tego produktu: '.$offersUrl;
        }

        return $lines;
    }

    /** @param  array<string, mixed>  $item */
    private function catalogIdFor(array $item): ?string
    {
        if (isset($item['catalog_id']) && is_string($item['catalog_id']) && trim($item['catalog_id']) !== '') {
            return trim($item['catalog_id']);
        }

        if (isset($item['offers_url']) && is_string($item['offers_url']) && preg_match('#/katalog/care/([^/?\#]+)#', $item['offers_url'], $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /** @param  list<PublicOffer>  $offers */
    private function hasAvailableOffer(array $offers): bool
    {
        foreach ($offers as $offer) {
            if ($offer->freeQty > 0) {
                return true;
            }
        }

        return false;
    }

    private function formatGrosze(int $grosze): string
    {
        return number_format($grosze / 100, 2, ',', ' ').' zł';
    }

    private function daysLabel(int $days): string
    {
        return $days === 1 ? '1 dzień' : $days.' dni';
    }
}
