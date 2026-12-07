<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Services\Data\SubmitServiceRequestData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServiceRequest;
use App\Domain\Shops\Services\Models\ServiceRequestContact;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use App\Domain\Shops\Services\ServiceRequests;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Składa zgłoszenie usługi (gość ze zgodą na przetwarzanie danych lub zalogowany użytkownik).
 * Egzekwuje limity dzienne, blokadę zgłoszenia własnej firmy i dostępność oferty.
 */
class SubmitServiceRequest
{
    public function __construct(
        private Access $access,
        private ServiceRequests $requests,
    ) {}

    public function handle(?User $actor, SubmitServiceRequestData $data): ServiceRequest
    {
        $config = $this->requests->config();
        $guestEnabled = (bool) ($config['guest_enabled'] ?? true);
        $dailyPerUser = max(1, (int) ($config['daily_per_user'] ?? 10));
        $dailyPerEmail = max(1, (int) ($config['daily_per_email'] ?? 10));
        $pseudonymizeDays = max(1, (int) ($config['pseudonymize_days'] ?? 90));

        if ($actor === null) {
            if (! $guestEnabled) {
                throw ValidationException::withMessages([
                    'form' => 'Zgłaszanie usług przez gości jest obecnie wyłączone. Zaloguj się, aby wysłać zgłoszenie.',
                ]);
            }
        } elseif ($actor->isSuspended()) {
            throw new AuthorizationException('Konto jest zawieszone. Skontaktuj się z administratorem.');
        }

        $contactName = trim($data->contactName);
        if ($contactName === '' && $actor !== null) {
            $contactName = trim($actor->name);
        }

        $contactEmail = self::trimmedOrNull($data->contactEmail);
        if ($contactEmail === null && $actor !== null) {
            $contactEmail = self::trimmedOrNull($actor->email);
        }

        $contactPhone = self::trimmedOrNull($data->contactPhone);
        $contactAddress = self::trimmedOrNull($data->contactAddress);
        $city = trim($data->city);
        $preferredDate = self::trimmedOrNull($data->preferredDate);
        $preferredTimeNote = self::trimmedOrNull($data->preferredTimeNote);
        $description = self::trimmedOrNull($data->description);

        $today = now((string) config('app.display_timezone'))->toDateString();

        Validator::make(
            [
                'service_offer_id' => $data->serviceOfferId,
                'contact_name' => $contactName,
                'contact_email' => $contactEmail,
                'contact_phone' => $contactPhone,
                'contact_address' => $contactAddress,
                'city' => $city,
                'preferred_date' => $preferredDate,
                'preferred_time_note' => $preferredTimeNote,
                'tank_volume_l' => $data->tankVolumeL,
                'description' => $description,
                'data_consent' => $data->dataConsent,
            ],
            [
                'service_offer_id' => ['required', 'integer', 'min:1'],
                'contact_name' => ['required', 'string', 'min:2', 'max:160'],
                'contact_email' => ['nullable', 'email', 'max:254'],
                'contact_phone' => ['nullable', 'string', 'min:5', 'max:32', 'regex:/^[0-9+\s().-]{5,32}$/'],
                'contact_address' => ['nullable', 'string', 'max:255'],
                'city' => ['required', 'string', 'min:2', 'max:120'],
                'preferred_date' => ['nullable', 'date_format:Y-m-d', "after_or_equal:{$today}"],
                'preferred_time_note' => ['nullable', 'string', 'max:120'],
                'tank_volume_l' => ['nullable', 'integer', 'min:1', 'max:100000'],
                'description' => ['nullable', 'string', 'max:3000'],
                'data_consent' => $actor === null ? ['accepted'] : ['boolean'],
            ],
            [
                'contact_name.required' => 'Podaj imię lub nazwę do kontaktu.',
                'contact_email.email' => 'Podaj poprawny adres e-mail.',
                'contact_phone.regex' => 'Podaj poprawny numer telefonu.',
                'city.required' => 'Podaj miejscowość realizacji usługi.',
                'preferred_date.after_or_equal' => 'Preferowana data nie może być z przeszłości.',
                'data_consent.accepted' => 'Zaznacz zgodę na przetwarzanie danych osobowych w celu obsługi zgłoszenia.',
            ],
            [
                'contact_name' => 'imię do kontaktu',
                'contact_email' => 'adres e-mail',
                'contact_phone' => 'telefon',
                'contact_address' => 'adres',
                'city' => 'miejscowość',
                'preferred_date' => 'preferowana data',
                'preferred_time_note' => 'preferowana pora',
                'tank_volume_l' => 'pojemność zbiornika',
                'description' => 'opis zlecenia',
                'data_consent' => 'zgoda na przetwarzanie danych',
            ],
        )->validate();

        if ($contactEmail === null && $contactPhone === null) {
            throw ValidationException::withMessages([
                'contact_email' => 'Podaj adres e-mail lub numer telefonu, aby usługodawca mógł się z Tobą skontaktować.',
            ]);
        }

        $emailHash = $this->requests->emailHash($contactEmail);
        $dayStartUtc = now((string) config('app.display_timezone'))->startOfDay()->utc();

        return DB::transaction(function () use (
            $actor,
            $data,
            $contactName,
            $contactEmail,
            $contactPhone,
            $contactAddress,
            $city,
            $preferredDate,
            $preferredTimeNote,
            $description,
            $emailHash,
            $dayStartUtc,
            $dailyPerUser,
            $dailyPerEmail,
            $pseudonymizeDays,
        ): ServiceRequest {
            if ($actor !== null) {
                User::query()->lockForUpdate()->findOrFail($actor->id);
            }

            $offer = ServiceOffer::withoutGlobalScopes()
                ->with(['shop', 'location', 'category'])
                ->find($data->serviceOfferId);

            if ($offer === null) {
                throw ValidationException::withMessages([
                    'service_offer_id' => 'Wybrana oferta usługi nie istnieje.',
                ]);
            }

            if ($actor !== null && $this->access->isMember($actor, $offer->shop_id)) {
                throw new AuthorizationException('Nie możesz wysłać zgłoszenia do własnej firmy.');
            }

            $locationActive = Location::withoutGlobalScopes()
                ->where('shop_id', $offer->shop_id)
                ->whereKey($offer->location_id)
                ->where('active', true)
                ->exists();
            $categoryActive = ServiceCategory::query()
                ->whereKey($offer->category_id)
                ->where('active', true)
                ->exists();

            if (
                $offer->state !== ServiceOfferState::Published
                || $offer->shop->state !== ShopState::Active
                || ! $offer->shop->supportsServices()
                || ! $locationActive
                || ! $categoryActive
            ) {
                throw ValidationException::withMessages([
                    'service_offer_id' => 'Wybrana oferta usługi nie jest obecnie dostępna.',
                ]);
            }

            if ($actor !== null) {
                $userToday = ServiceRequest::withoutGlobalScopes()
                    ->where('user_id', $actor->id)
                    ->where('created_at', '>=', $dayStartUtc)
                    ->count();

                if ($userToday >= $dailyPerUser) {
                    throw ValidationException::withMessages([
                        'form' => "Osiągnięto dzienny limit zgłoszeń usług ({$dailyPerUser}). Spróbuj ponownie jutro.",
                    ]);
                }
            }

            if ($emailHash !== null) {
                $emailToday = ServiceRequest::withoutGlobalScopes()
                    ->where('email_hash', $emailHash)
                    ->where('created_at', '>=', $dayStartUtc)
                    ->count();

                if ($emailToday >= $dailyPerEmail) {
                    throw ValidationException::withMessages([
                        'form' => "Osiągnięto dzienny limit zgłoszeń usług dla tego adresu e-mail ({$dailyPerEmail}). Spróbuj ponownie jutro.",
                    ]);
                }
            }

            $now = now();
            /** @var ServiceRequest $request */
            $request = ServiceRequest::withoutEvents(static fn (): ServiceRequest => ServiceRequest::query()->create([
                'public_id' => 'srv_'.Str::ulid()->toBase32(),
                'service_offer_id' => $offer->id,
                'shop_id' => $offer->shop_id,
                'user_id' => $actor?->id,
                'state' => ServiceRequestState::New,
                'service_title' => $offer->title,
                'price_from_grosze' => $offer->price_from_grosze,
                'price_to_grosze' => $offer->price_to_grosze,
                'price_unit' => $offer->price_unit,
                'service_mode' => $offer->service_mode,
                'city' => $city,
                'preferred_date' => $preferredDate,
                'preferred_time_note' => $preferredTimeNote,
                'tank_volume_l' => $data->tankVolumeL,
                'description' => $description,
                'consent_accepted_at' => $actor === null ? $now : null,
                'email_hash' => $emailHash,
                'version' => 1,
                'pseudonymize_at' => $actor === null ? $now->copy()->addDays($pseudonymizeDays) : null,
            ]));

            ServiceRequestContact::query()->create([
                'request_id' => $request->id,
                'name' => $contactName,
                'email' => $contactEmail,
                'phone' => $contactPhone,
                'address' => $contactAddress,
            ]);

            $this->requests->event($request, null, $actor, 'Złożono zgłoszenie usługi');
            $this->requests->notify($request, 'submitted');

            $log = activity('service_requests')
                ->performedOn($request)
                ->event('service_request_submitted')
                ->withProperties([
                    'shop_id' => $request->shop_id,
                    'service_offer_id' => $request->service_offer_id,
                    'public_id' => $request->public_id,
                    'guest' => $actor === null,
                ]);
            $actor !== null ? $log->causedBy($actor) : $log->causedByAnonymous();
            $log->log('Złożono zgłoszenie usługi.');

            return $request->refresh();
        });
    }

    private static function trimmedOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim(str_replace(["\r\n", "\r"], "\n", $value));

        return $trimmed !== '' ? $trimmed : null;
    }
}
