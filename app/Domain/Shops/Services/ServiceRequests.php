<?php

namespace App\Domain\Shops\Services;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Notifications\ServiceRequestNotice;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestEvent;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Wspólne klocki operacji na zgłoszeniu usługi: blokada, zmiana stanu z historią, hashe anty-spam i powiadomienia afterCommit.
 */
class ServiceRequests
{
    public function __construct(private Settings $settings) {}

    /** @return array<string, mixed> */
    public function config(): array
    {
        /** @var array<string, mixed> */
        return (array) $this->settings->get(SettingKey::ServiceRequests);
    }

    /** Blokuje nagłówek zgłoszenia (wywołać w transakcji). */
    public function lock(ServiceRequest $request): ServiceRequest
    {
        return ServiceRequest::withoutGlobalScopes()->lockForUpdate()->findOrFail($request->id);
    }

    /** Zmienia stan, zapisuje historię; stan końcowy ustawia termin pseudonimizacji. */
    public function move(
        ServiceRequest $request,
        ServiceRequestState $to,
        ?User $actor,
        ?string $reason = null,
    ): void {
        $from = $request->state;
        $request->state = $to;
        $request->version++;

        if ($to->isFinal()) {
            $days = max(1, (int) ($this->config()['pseudonymize_days'] ?? 90));
            $request->finished_at = now();
            $request->pseudonymize_at = now()->addDays($days);
        }

        $request->save();
        $this->event($request, $from, $actor, $reason);
    }

    public function event(
        ServiceRequest $request,
        ?ServiceRequestState $from,
        ?User $actor,
        ?string $reason = null,
    ): void {
        ServiceRequestEvent::query()->create([
            'shop_id' => $request->shop_id,
            'request_id' => $request->id,
            'request_version' => $request->version,
            'from_state' => $from,
            'to_state' => $request->state,
            'reason' => $reason === null ? null : mb_substr(trim($reason), 0, 500),
            'actor_id' => $actor?->id,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Wysyła powiadomienia po zatwierdzeniu transakcji (przy rollbacku nic nie wychodzi).
     * Rodzaje: submitted, accepted, rejected, completed, cancelled_by_customer, cancelled_by_shop.
     */
    public function notify(ServiceRequest $request, string $kind): void
    {
        $requestId = $request->id;

        DB::afterCommit(function () use ($requestId, $kind): void {
            $current = ServiceRequest::withoutGlobalScopes()->with(['shop', 'customer', 'contact'])->find($requestId);
            if ($current === null) {
                return;
            }

            if ($kind === 'submitted' || $kind === 'cancelled_by_customer') {
                $shopRecipients = User::query()
                    ->whereNull('suspended_at')
                    ->whereIn('id', Member::withoutGlobalScopes()->where('shop_id', $current->shop_id)->pluck('user_id'))
                    ->get();

                if ($shopRecipients->isNotEmpty()) {
                    $notice = new ServiceRequestNotice($current, $kind, 'shop');
                    foreach ($shopRecipients as $recipient) {
                        $notice->dispatchTo($recipient, countsTowardsDailyLimit: false);
                    }
                }
            }

            $customerKind = match ($kind) {
                'submitted' => 'submitted_confirmation',
                'accepted', 'rejected', 'completed', 'cancelled_by_shop' => $kind,
                default => null,
            };

            if ($customerKind === null || ! $current->contactVisible()) {
                return;
            }

            if ($current->user_id !== null) {
                $customer = $current->customer;
                if ($customer !== null && ! $customer->isSuspended()) {
                    (new ServiceRequestNotice($current, $customerKind, 'customer'))
                        ->dispatchTo($customer, countsTowardsDailyLimit: false);
                }

                return;
            }

            $guestEmail = $current->contact?->email;
            if (is_string($guestEmail) && trim($guestEmail) !== '') {
                Notification::route('mail', trim($guestEmail))
                    ->notify(new ServiceRequestNotice($current, $customerKind, 'guest'));
            }
        });
    }

    public function emailHash(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }

        $normalized = mb_strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }

    public function ipRateLimitKey(string $ip): string
    {
        return 'service-request:ip:'.hash_hmac('sha256', $ip, (string) config('app.key'));
    }
}
