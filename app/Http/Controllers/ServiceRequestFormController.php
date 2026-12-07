<?php

namespace App\Http\Controllers;

use App\Domain\Shops\Access;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Services\Actions\SubmitServiceRequest;
use App\Domain\Shops\Services\Data\SubmitServiceRequestData;
use App\Domain\Shops\Services\Models\ServiceOffer;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\ServiceRequests;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/** Publiczny formularz „Zamów usługę” (gość ze zgodą na przetwarzanie danych lub zalogowany użytkownik). */
class ServiceRequestFormController
{
    public function create(Request $request, int $offer, ServiceRequests $requests, Access $access): View
    {
        $serviceOffer = $this->findAvailableOffer($offer);
        $config = $requests->config();
        $user = $request->user();

        return view('services.request', [
            'offer' => $serviceOffer,
            'formToken' => Crypt::encryptString((string) now()->timestamp),
            'guestEnabled' => (bool) ($config['guest_enabled'] ?? true),
            'isOwnShop' => $user !== null && $access->isMember($user, $serviceOffer->shop_id),
        ]);
    }

    public function store(
        Request $request,
        int $offer,
        ServiceRequests $requests,
        SubmitServiceRequest $submit,
    ): RedirectResponse {
        $serviceOffer = $this->findAvailableOffer($offer);
        $config = $requests->config();

        $rateMax = max(1, (int) ($config['rate_per_ip_max'] ?? 5));
        $rateWindow = max(60, (int) ($config['rate_per_ip_window_seconds'] ?? 3600));
        $rateKey = $requests->ipRateLimitKey((string) $request->ip());

        if (RateLimiter::tooManyAttempts($rateKey, $rateMax)) {
            abort(429, headers: ['Retry-After' => (string) RateLimiter::availableIn($rateKey)]);
        }
        RateLimiter::hit($rateKey, $rateWindow);

        $minSeconds = max(0, (int) ($config['form_timer_min_seconds'] ?? 3));
        $maxSeconds = max($minSeconds, (int) ($config['form_timer_max_seconds'] ?? 3600));
        if ($request->filled('fax') || ! $this->filledInTime($request, $minSeconds, $maxSeconds)) {
            return back()
                ->withInput($request->only([
                    'contact_name', 'contact_email', 'contact_phone', 'contact_address',
                    'city', 'preferred_date', 'preferred_time_note', 'tank_volume_l', 'description',
                ]))
                ->withErrors(['form' => 'Nie udało się wysłać formularza. Spróbuj ponownie za chwilę.']);
        }

        $tankVolumeRaw = $request->input('tank_volume_l');
        $tankVolume = null;
        if ($tankVolumeRaw !== null && $tankVolumeRaw !== '') {
            if (! is_scalar($tankVolumeRaw) || preg_match('/^\d+$/', trim((string) $tankVolumeRaw)) !== 1) {
                return back()
                    ->withInput($request->except('fax', 'form_token'))
                    ->withErrors(['tank_volume_l' => 'Podaj pojemność zbiornika jako liczbę całkowitą w litrach.']);
            }
            $tankVolume = (int) trim((string) $tankVolumeRaw);
        }

        $created = $submit->handle(
            $request->user(),
            new SubmitServiceRequestData(
                serviceOfferId: $serviceOffer->id,
                contactName: is_string($request->input('contact_name')) ? $request->input('contact_name') : '',
                contactEmail: is_string($request->input('contact_email')) ? $request->input('contact_email') : null,
                contactPhone: is_string($request->input('contact_phone')) ? $request->input('contact_phone') : null,
                city: is_string($request->input('city')) ? $request->input('city') : '',
                contactAddress: is_string($request->input('contact_address')) ? $request->input('contact_address') : null,
                preferredDate: is_string($request->input('preferred_date')) ? $request->input('preferred_date') : null,
                preferredTimeNote: is_string($request->input('preferred_time_note')) ? $request->input('preferred_time_note') : null,
                tankVolumeL: $tankVolume,
                description: is_string($request->input('description')) ? $request->input('description') : null,
                dataConsent: $request->boolean('data_consent'),
            ),
        );

        if ($request->user() !== null) {
            return redirect()
                ->route('account.service-requests.show', $created->id)
                ->with('status', "Zgłoszenie {$created->public_id} zostało wysłane do usługodawcy.");
        }

        return redirect()
            ->route('services.request.sent')
            ->with('service_request_public_id', $created->public_id)
            ->with('service_request_title', $created->service_title)
            ->with('service_request_shop', $serviceOffer->shop->name);
    }

    public function sent(Request $request): View
    {
        return view('services.request-sent', [
            'publicId' => is_string($request->session()->get('service_request_public_id'))
                ? $request->session()->get('service_request_public_id')
                : null,
            'serviceTitle' => is_string($request->session()->get('service_request_title'))
                ? $request->session()->get('service_request_title')
                : null,
            'shopName' => is_string($request->session()->get('service_request_shop'))
                ? $request->session()->get('service_request_shop')
                : null,
        ]);
    }

    private function findAvailableOffer(int $offerId): ServiceOffer
    {
        $serviceOffer = ServiceOffer::withoutGlobalScopes()
            ->with(['shop', 'location', 'category'])
            ->find($offerId);

        if (
            $serviceOffer === null
            || $serviceOffer->state !== ServiceOfferState::Published
            || $serviceOffer->shop->state !== ShopState::Active
            || ! $serviceOffer->shop->supportsServices()
            || ! $serviceOffer->location->active
            || ! $serviceOffer->category->active
        ) {
            abort(404);
        }

        return $serviceOffer;
    }

    private function filledInTime(Request $request, int $min, int $max): bool
    {
        try {
            $age = now()->timestamp - (int) Crypt::decryptString((string) $request->input('form_token'));
        } catch (DecryptException) {
            return false;
        }

        return $age >= $min && $age <= $max;
    }
}
