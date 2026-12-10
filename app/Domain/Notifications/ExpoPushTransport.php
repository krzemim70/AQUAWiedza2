<?php

namespace App\Domain\Notifications;

use App\Domain\Notifications\Data\PushDeliveryResult;
use App\Domain\Notifications\Data\PushPayload;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Wysyła pojedyncze mobilne powiadomienie push przez Expo Push API z użyciem fasady Http. */
class ExpoPushTransport
{
    public function __construct(private Settings $settings) {}

    public function send(MobilePushDevice $device, PushPayload $payload): PushDeliveryResult
    {
        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::MobilePush);
        if (! (bool) ($config['enabled'] ?? false)) {
            return new PushDeliveryResult(false, false, null, 'Kanał mobilnych powiadomień push jest wyłączony.');
        }

        $url = trim((string) ($config['expo_api_url'] ?? ''));
        if ($url === '') {
            return new PushDeliveryResult(false, false, null, 'Brak skonfigurowanego adresu usługi Expo Push API.');
        }

        $timeout = max(1, (int) ($config['timeout_seconds'] ?? 5));
        $data = ['url' => $payload->url];
        if ($payload->tag !== null && $payload->tag !== '') {
            $data['tag'] = $payload->tag;
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post($url, [
                    'to' => $device->expo_token,
                    'title' => $payload->title,
                    'body' => $payload->body,
                    'data' => $data,
                    'sound' => 'default',
                ]);
        } catch (ConnectionException $exception) {
            return new PushDeliveryResult(false, false, null, $exception->getMessage());
        }

        $status = $response->status();
        if (in_array($status, [404, 410], true)) {
            return new PushDeliveryResult(false, true, $status, 'Urządzenie push nie jest już zarejestrowane.');
        }

        if (! $response->successful()) {
            return new PushDeliveryResult(false, false, $status, 'Odpowiedź Expo Push API: HTTP '.$status);
        }

        $ticket = $response->json('data');
        if (is_array($ticket) && array_is_list($ticket) && isset($ticket[0]) && is_array($ticket[0])) {
            $ticket = $ticket[0];
        }

        if (is_array($ticket) && ($ticket['status'] ?? null) === 'error') {
            $details = is_array($ticket['details'] ?? null) ? $ticket['details'] : [];
            $errorCode = is_string($details['error'] ?? null) ? $details['error'] : '';
            $message = is_string($ticket['message'] ?? null) ? $ticket['message'] : 'Błąd wysyłki Expo Push API.';

            return new PushDeliveryResult(
                success: false,
                expired: $errorCode === 'DeviceNotRegistered',
                statusCode: $status,
                reason: $message,
            );
        }

        return new PushDeliveryResult(true, false, $status);
    }
}
