<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Models\Member;
use App\Domain\Shops\Notifications\ServiceRequestNotice;
use App\Domain\Shops\Services\Data\ServiceRequestMessageData;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestMessage;
use App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor;
use App\Domain\Shops\Services\Policies\ServiceRequestPolicy;
use App\Domain\Shops\Services\ServiceRequests;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Zapisuje wiadomość w wątku zgłoszenia usługi (zalogowany klient lub członek firmy),
 * egzekwuje limit długości, okno po zakończeniu, limit wysyłki i zbiorczy throttling powiadomień.
 */
class SendServiceRequestMessage
{
    public function __construct(
        private ServiceRequests $requests,
        private ServiceRequestPolicy $policy,
    ) {}

    public function handle(
        User $actor,
        ServiceRequest $request,
        ServiceRequestMessageData $data,
        ?ServiceRequestMessageAuthor $asRole = null,
    ): ServiceRequestMessage {
        $config = $this->requests->config();
        $maxLength = max(50, (int) ($config['message_max_length'] ?? 1000));
        $rateLimitMax = max(1, (int) ($config['message_rate_limit_max'] ?? 20));
        $rateLimitWindowMinutes = max(1, (int) ($config['message_rate_limit_window_minutes'] ?? 60));
        $throttleMinutes = max(1, (int) ($config['message_notify_throttle_minutes'] ?? 15));

        $body = trim(str_replace(["\r\n", "\r"], "\n", $data->body));

        Validator::make(['body' => $body], [
            'body' => ['required', 'string', 'max:'.$maxLength],
        ], [
            'body.required' => 'Wpisz treść wiadomości.',
            'body.max' => 'Wiadomość może mieć najwyżej :max znaków.',
        ])->validate();

        return DB::transaction(function () use (
            $actor,
            $request,
            $asRole,
            $body,
            $rateLimitMax,
            $rateLimitWindowMinutes,
            $throttleMinutes,
        ): ServiceRequestMessage {
            $locked = $this->requests->lock($request);
            $locked->loadMissing('shop');
            $this->policy->sendMessage($actor, $locked, $asRole)->authorize();

            $authorRole = $this->policy->resolveMessageRole($actor, $locked, $asRole);
            if ($authorRole === null) {
                throw new AuthorizationException('Brak dostępu do wiadomości tego zgłoszenia.');
            }

            $windowStart = now()->subMinutes($rateLimitWindowMinutes);
            $recentCount = ServiceRequestMessage::query()
                ->where('author_id', $actor->id)
                ->where('created_at', '>=', $windowStart)
                ->count();

            if ($recentCount >= $rateLimitMax) {
                throw ValidationException::withMessages([
                    'body' => "Przekroczono limit wysyłki wiadomości ({$rateLimitMax} w ciągu {$rateLimitWindowMinutes} min). Spróbuj ponownie później.",
                ]);
            }

            $message = ServiceRequestMessage::query()->create([
                'request_id' => $locked->id,
                'shop_id' => $locked->shop_id,
                'author_role' => $authorRole,
                'author_id' => $actor->id,
                'body' => $body,
                'read_at' => null,
            ]);

            $recipientSide = $authorRole === ServiceRequestMessageAuthor::Customer ? 'shop' : 'customer';
            if ($this->claimNotificationSlot($locked->id, $recipientSide, $throttleMinutes)) {
                $requestId = $locked->id;
                DB::afterCommit(function () use ($requestId, $recipientSide): void {
                    $this->dispatchNotifications($requestId, $recipientSide);
                });
            }

            return $message;
        });
    }

    private function claimNotificationSlot(int $requestId, string $recipientSide, int $throttleMinutes): bool
    {
        $now = now();
        $existing = DB::table('service_request_message_notices')
            ->where('request_id', $requestId)
            ->where('recipient_side', $recipientSide)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $lastNotifiedAt = Carbon::parse((string) $existing->last_notified_at);
            if ($lastNotifiedAt->copy()->addMinutes($throttleMinutes)->isFuture()) {
                return false;
            }

            DB::table('service_request_message_notices')
                ->where('request_id', $requestId)
                ->where('recipient_side', $recipientSide)
                ->update(['last_notified_at' => $now]);

            return true;
        }

        DB::table('service_request_message_notices')->insert([
            'request_id' => $requestId,
            'recipient_side' => $recipientSide,
            'last_notified_at' => $now,
        ]);

        return true;
    }

    private function dispatchNotifications(int $requestId, string $recipientSide): void
    {
        $serviceRequest = ServiceRequest::withoutGlobalScopes()->with(['shop', 'customer'])->find($requestId);
        if ($serviceRequest === null || ! $serviceRequest->contactVisible()) {
            return;
        }

        /** @var list<User> $recipients */
        $recipients = $recipientSide === 'shop'
            ? User::query()
                ->whereNull('suspended_at')
                ->whereIn('id', Member::withoutGlobalScopes()->where('shop_id', $serviceRequest->shop_id)->pluck('user_id'))
                ->get()
                ->all()
            : ($serviceRequest->customer instanceof User && ! $serviceRequest->customer->isSuspended() ? [$serviceRequest->customer] : []);

        if ($recipients === []) {
            return;
        }

        $notice = new ServiceRequestNotice($serviceRequest, 'message', $recipientSide);
        foreach ($recipients as $recipient) {
            $notice->dispatchTo($recipient);
        }
    }
}
