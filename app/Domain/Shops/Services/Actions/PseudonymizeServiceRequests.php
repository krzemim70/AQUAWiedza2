<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\ServiceRequests;
use Illuminate\Support\Facades\DB;

/**
 * Po okresie retencji (domyślnie 90 dni od stanu końcowego lub utworzenia dla gości) albo przy usunięciu konta
 * usuwa dane kontaktowe, czyści opisy, powody i treści wiadomości oraz odłącza konto użytkownika.
 */
class PseudonymizeServiceRequests
{
    public function __construct(private ServiceRequests $requests) {}

    public function handle(?int $userId = null): int
    {
        $count = 0;
        $days = max(1, (int) ($this->requests->config()['pseudonymize_days'] ?? 90));
        $now = now();

        $query = ServiceRequest::withoutGlobalScopes()->whereNull('pseudonymized_at');
        if ($userId !== null) {
            $query->where('user_id', $userId);
        } else {
            $guestCutoff = $now->copy()->subDays($days);
            $query->where(static function ($q) use ($now, $guestCutoff): void {
                $q->where('pseudonymize_at', '<=', $now)
                    ->orWhere(static function ($guest) use ($guestCutoff): void {
                        $guest->whereNull('user_id')
                            ->where('created_at', '<=', $guestCutoff);
                    });
            });
        }

        $ids = $query->orderBy('id')->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$count): void {
                $request = ServiceRequest::withoutGlobalScopes()->lockForUpdate()->find($id);
                if ($request === null || $request->pseudonymized_at !== null) {
                    return;
                }

                $customerId = $request->user_id;
                $request->contact()->delete();
                $request->messages()->update([
                    'body' => null,
                    'author_id' => null,
                    'pseudonymized_at' => now(),
                ]);
                DB::table('service_request_message_notices')->where('request_id', $id)->delete();
                $request->events()->update(['reason' => null]);
                if ($customerId !== null) {
                    $request->events()->where('actor_id', $customerId)->update(['actor_id' => null]);
                }

                $request->forceFill([
                    'user_id' => null,
                    'description' => null,
                    'preferred_time_note' => null,
                    'rejection_reason' => null,
                    'cancellation_reason' => null,
                    'email_hash' => null,
                    'pseudonymized_at' => now(),
                ]);
                $request->version++;
                $request->save();

                $this->requests->event($request, $request->state, null, 'Pseudonimizacja danych klienta');
                $count++;
            });
        }

        return $count;
    }
}
