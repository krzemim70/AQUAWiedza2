<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\Models\Offer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Przypisuje lub usuwa identyfikator `external_sku` z systemu sklepu na ofercie placówki. */
class UpdateOfferExternalSku
{
    public function __construct(private Access $access) {}

    public function handle(User|ShopApiActor $actor, Offer $offer, ?string $externalSku): Offer
    {
        $this->authorize($actor, $offer->shop_id);

        $normalized = $externalSku !== null ? trim($externalSku) : null;
        if ($normalized === '') {
            $normalized = null;
        }

        Validator::make(['external_sku' => $normalized], [
            'external_sku' => ['nullable', 'string', 'max:64', 'regex:/^[\x21-\x7E]+$/'],
        ], [
            'external_sku.regex' => 'Identyfikator external_sku może zawierać wyłącznie drukowalne znaki ASCII bez spacji.',
        ], ['external_sku' => 'external_sku'])->validate();

        return DB::transaction(function () use ($actor, $offer, $normalized): Offer {
            $locked = Offer::where('shop_id', $offer->shop_id)->lockForUpdate()->findOrFail($offer->id);
            $this->authorize($actor, $locked->shop_id);

            if ($normalized !== null) {
                $conflict = Offer::query()
                    ->where('shop_id', $locked->shop_id)
                    ->where('location_id', $locked->location_id)
                    ->where('external_sku', $normalized)
                    ->where('id', '!=', $locked->id)
                    ->exists();

                if ($conflict) {
                    throw ValidationException::withMessages([
                        'external_sku' => "Identyfikator external_sku „{$normalized}” jest już przypisany do innej oferty w tej placówce.",
                    ]);
                }
            }

            $previous = $locked->external_sku;
            if ($previous !== $normalized) {
                $locked->forceFill([
                    'external_sku' => $normalized,
                    'version' => $locked->version + 1,
                ])->save();

                $entry = activity()
                    ->performedOn($locked)
                    ->withProperties([
                        'shop_id' => $locked->shop_id,
                        'old_external_sku' => $previous,
                        'new_external_sku' => $normalized,
                        ...($actor instanceof ShopApiActor ? [
                            'token_id' => $actor->tokenId,
                            'token_name' => $actor->tokenName,
                        ] : []),
                    ]);

                if ($actor instanceof User) {
                    $entry->causedBy($actor);
                }

                $entry->log('Zaktualizowano mapowanie external_sku oferty.');
            }

            return $locked->refresh();
        });
    }

    private function authorize(User|ShopApiActor $actor, int $shopId): void
    {
        if ($actor instanceof User) {
            $this->access->authorizeMember($actor, $shopId);

            return;
        }

        if ($actor->shopId !== $shopId) {
            throw new AuthorizationException('Brak dostępu do oferty tego sklepu.');
        }
    }
}
