<?php

namespace App\Domain\IdentityAccess\Contracts;

use App\Domain\IdentityAccess\Models\Consent;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Odczyt i zapis zgody marketingowej (newsletter) w tabeli `consents` modułu IdentityAccess. */
class MarketingConsent
{
    public function __construct(private Settings $settings) {}

    public function isGranted(int $userId): bool
    {
        $granted = Consent::query()
            ->where('user_id', $userId)
            ->where('document', 'newsletter')
            ->latest('id')
            ->value('granted');

        return (bool) $granted;
    }

    public function set(User $user, bool $granted, ?string $ip = null): void
    {
        DB::transaction(function () use ($user, $granted, $ip): void {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            $latest = Consent::forUser($locked)->where('document', 'newsletter')->latest('id')->first();

            if ($latest !== null && $latest->granted === $granted) {
                return;
            }

            if (! $granted && $latest === null) {
                return;
            }

            $version = ! $granted
                ? $latest->document_version
                : (string) $this->settings->get(SettingKey::ConsentVersion);

            Consent::create([
                'user_id' => $locked->id,
                'document' => 'newsletter',
                'document_version' => $version,
                'granted' => $granted,
                'ip' => $ip,
                'created_at' => now(),
            ]);
        });
    }
}
