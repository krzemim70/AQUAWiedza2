<?php

namespace App\Domain\Notifications\Actions;

use App\Domain\IdentityAccess\Contracts\MarketingConsent;
use App\Domain\Notifications\Topic;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveNotificationPreference
{
    public function __construct(
        private ?MarketingConsent $marketingConsent = null,
    ) {}

    public function handle(
        User $user,
        Topic $topic,
        ?bool $email = null,
        ?bool $push = null,
        ?string $ip = null,
    ): void {
        if ($topic->isTransactional() && $email === false) {
            throw ValidationException::withMessages([
                'categories' => 'Powiadomienia transakcyjne są zawsze wysyłane i nie można ich wyłączyć.',
            ]);
        }

        $update = [];
        if ($email !== null) {
            $update[] = 'email';
            $update[] = 'email_decided_at';
        }
        if ($push !== null) {
            $update[] = 'push';
        }
        if ($update === []) {
            return;
        }

        DB::transaction(function () use ($user, $topic, $email, $push, $ip, $update): void {
            DB::table('notification_preferences')->upsert([
                [
                    'user_id' => $user->id,
                    'topic' => $topic->value,
                    'email' => $email ?? $topic->defaultEmail(),
                    'push' => $push ?? false,
                    'email_decided_at' => $email !== null ? now() : null,
                ],
            ], ['user_id', 'topic'], $update);

            if ($topic->requiresMarketingConsent() && $email !== null) {
                ($this->marketingConsent ?? app(MarketingConsent::class))->set($user, $email, $ip);
            }
        });
    }
}
