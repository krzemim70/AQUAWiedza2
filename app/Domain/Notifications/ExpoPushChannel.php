<?php

namespace App\Domain\Notifications;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Notifications\Contracts\WebPushNotification;
use App\Domain\Notifications\Models\MobilePushDevice;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/** Kanał powiadomień push dla urządzeń mobilnych (Expo), wywoływany wyłącznie przez NotificationGate. */
class ExpoPushChannel
{
    public function __construct(
        private ExpoPushTransport $transport,
        private ResolveAccess $access,
        private Settings $settings,
    ) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! $notification instanceof WebPushNotification) {
            return;
        }

        /** @var array<string, mixed> $config */
        $config = (array) $this->settings->get(SettingKey::MobilePush);
        if (! (bool) ($config['enabled'] ?? false)) {
            return;
        }

        if (! $this->access->handle($notifiable, Feature::PushNotifications)->allowed) {
            return;
        }

        $payload = $notification->toWebPush($notifiable);
        if ($payload === null) {
            return;
        }

        $devices = MobilePushDevice::where('user_id', $notifiable->id)->orderBy('id')->get();
        foreach ($devices as $device) {
            $result = $this->transport->send($device, $payload);

            if ($result->success) {
                $device->update(['last_used_at' => now()]);

                continue;
            }

            if ($result->isSubscriptionExpired()) {
                $device->delete();

                continue;
            }

            Log::warning('Wysyłka mobilnego powiadomienia push nie powiodła się.', [
                'device_id' => $device->id,
                'platform' => $device->platform->value,
                'status_code' => $result->statusCode,
                'reason' => $result->reason,
            ]);
        }
    }
}
