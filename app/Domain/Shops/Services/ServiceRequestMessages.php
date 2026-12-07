<?php

namespace App\Domain\Shops\Services;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Services\Models\ServiceRequestMessage;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;

/** Odczyt liczników nieprzeczytanych wiadomości i parametrów wątku zgłoszenia usługi. */
class ServiceRequestMessages
{
    public function __construct(private Settings $settings) {}

    public function maxLength(): int
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::ServiceRequests);

        return max(50, (int) ($config['message_max_length'] ?? 1000));
    }

    public function unreadCountForCustomer(int $userId): int
    {
        $now = now();

        return ServiceRequestMessage::withoutGlobalScopes()
            ->join('service_requests', 'service_requests.id', '=', 'service_request_messages.request_id')
            ->where('service_requests.user_id', $userId)
            ->whereNull('service_requests.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('service_requests.pseudonymize_at')
                    ->orWhere('service_requests.pseudonymize_at', '>', $now);
            })
            ->where('service_request_messages.author_role', ServiceRequestMessageAuthor::Shop->value)
            ->whereNull('service_request_messages.read_at')
            ->whereNull('service_request_messages.pseudonymized_at')
            ->count();
    }

    /**
     * @param  list<int>  $requestIds
     * @return array<int, int>
     */
    public function unreadCountsByRequestForCustomer(int $userId, array $requestIds): array
    {
        if ($requestIds === []) {
            return [];
        }

        $now = now();

        /** @var array<int|string, int|string> $rows */
        $rows = ServiceRequestMessage::withoutGlobalScopes()
            ->join('service_requests', 'service_requests.id', '=', 'service_request_messages.request_id')
            ->where('service_requests.user_id', $userId)
            ->whereIn('service_request_messages.request_id', $requestIds)
            ->whereNull('service_requests.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('service_requests.pseudonymize_at')
                    ->orWhere('service_requests.pseudonymize_at', '>', $now);
            })
            ->where('service_request_messages.author_role', ServiceRequestMessageAuthor::Shop->value)
            ->whereNull('service_request_messages.read_at')
            ->whereNull('service_request_messages.pseudonymized_at')
            ->selectRaw('service_request_messages.request_id as request_id, COUNT(*) as aggregate')
            ->groupBy('service_request_messages.request_id')
            ->pluck('aggregate', 'request_id')
            ->all();

        $result = [];
        foreach ($rows as $requestId => $count) {
            $result[(int) $requestId] = (int) $count;
        }

        return $result;
    }

    public function unreadCountForShop(int $shopId): int
    {
        $now = now();

        return ServiceRequestMessage::withoutGlobalScopes()
            ->join('service_requests', 'service_requests.id', '=', 'service_request_messages.request_id')
            ->where('service_request_messages.shop_id', $shopId)
            ->whereNull('service_requests.pseudonymized_at')
            ->where(static function ($query) use ($now): void {
                $query->whereNull('service_requests.pseudonymize_at')
                    ->orWhere('service_requests.pseudonymize_at', '>', $now);
            })
            ->where('service_request_messages.author_role', ServiceRequestMessageAuthor::Customer->value)
            ->whereNull('service_request_messages.read_at')
            ->whereNull('service_request_messages.pseudonymized_at')
            ->count();
    }
}
