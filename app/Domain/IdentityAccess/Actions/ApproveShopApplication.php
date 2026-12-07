<?php

namespace App\Domain\IdentityAccess\Actions;

use App\Domain\IdentityAccess\Models\ShopApplication;
use App\Domain\Shops\Actions\OpenShop;
use App\Domain\Shops\Models\ShopProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Akceptacja zgłoszenia sklepu: otwiera panel sklepu. Poziom konta (Tank/Fishroom) jest niezależny. */
class ApproveShopApplication
{
    public function __construct(private OpenShop $openShop) {}

    public function handle(User $actor, ShopApplication $application, ?string $reason = null): void
    {
        Gate::forUser($actor)->authorize('manage-users');

        DB::transaction(function () use ($actor, $application, $reason) {
            $application = ShopApplication::lockForUpdate()->findOrFail($application->id);
            if ($application->status !== ShopApplication::PENDING) {
                throw ValidationException::withMessages(['status' => 'Zgłoszenie zostało już rozpatrzone.']);
            }

            $application->forceFill(['status' => ShopApplication::APPROVED, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_reason' => $reason])->save();
            $profileType = ShopProfile::tryFrom((string) $application->profile_type) ?? ShopProfile::Shop;

            activity('shop_applications')
                ->performedOn($application)
                ->causedBy($actor)
                ->event('approved')
                ->withProperties(array_filter([
                    'nip' => $application->nip,
                    'profile_type' => $profileType->value,
                    'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
                ], static fn (mixed $value): bool => $value !== null))
                ->log('Zatwierdzono zgłoszenie sklepu.');
            // firma zweryfikowana: powstaje sklep w przygotowaniu, zgłaszający zostaje jego właścicielem
            $this->openShop->handle(
                $application->user,
                $application->company_name,
                $application->nip,
                address: $application->address,
                contactPhone: $application->phone,
                contactEmail: $application->user->email,
                prohibitedSpeciesDeclaredAt: $application->prohibited_species_declared_at,
                shopTermsVersion: $application->shop_terms_version,
                profileType: $profileType,
            );
        });
    }
}
