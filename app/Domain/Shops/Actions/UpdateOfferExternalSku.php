<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Access;
use App\Domain\Shops\Data\ShopApiActor;
use App\Domain\Shops\EanNumber;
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

    public function handle(
        User|ShopApiActor $actor,
        Offer $offer,
        ?string $externalSku,
        bool $updateExternalSku = true,
        ?string $ean = null,
        bool $updateEan = false,
    ): Offer {
        $this->authorize($actor, $offer->shop_id);

        $normalized = $externalSku !== null ? trim($externalSku) : null;
        if ($normalized === '') {
            $normalized = null;
        }
        $normalizedEan = EanNumber::normalizeBarcode($ean);

        Validator::make([
            'external_sku' => $updateExternalSku ? $normalized : null,
            'ean' => $updateEan ? $normalizedEan : null,
        ], [
            'external_sku' => ['nullable', 'string', 'max:64', 'regex:/^[\x21-\x7E]+$/'],
            'ean' => ['nullable', 'string', EanNumber::validationRule()],
        ], [
            'external_sku.regex' => 'Identyfikator external_sku może zawierać wyłącznie drukowalne znaki ASCII bez spacji.',
        ], ['external_sku' => 'external_sku', 'ean' => 'kod kreskowy'])->validate();

        return DB::transaction(function () use ($actor, $offer, $normalized, $updateExternalSku, $normalizedEan, $updateEan): Offer {
            $locked = Offer::where('shop_id', $offer->shop_id)->lockForUpdate()->findOrFail($offer->id);
            $this->authorize($actor, $locked->shop_id);

            if ($updateExternalSku && $normalized !== null) {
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

            $previousSku = $locked->external_sku;
            $previousEan = $locked->ean;
            $skuChanged = $updateExternalSku && $previousSku !== $normalized;
            $eanChanged = $updateEan && $previousEan !== $normalizedEan;

            if ($skuChanged || $eanChanged) {
                $updates = ['version' => $locked->version + 1];
                if ($skuChanged) {
                    $updates['external_sku'] = $normalized;
                }
                if ($eanChanged) {
                    $updates['ean'] = $normalizedEan;
                }
                $locked->forceFill($updates)->save();

                $entry = activity()
                    ->performedOn($locked)
                    ->withProperties([
                        'shop_id' => $locked->shop_id,
                        'old_external_sku' => $previousSku,
                        'new_external_sku' => $locked->external_sku,
                        'old_ean' => $previousEan,
                        'new_ean' => $locked->ean,
                        ...($actor instanceof ShopApiActor ? [
                            'token_id' => $actor->tokenId,
                            'token_name' => $actor->tokenName,
                        ] : []),
                    ]);

                if ($actor instanceof User) {
                    $entry->causedBy($actor);
                }

                $entry->log('Zaktualizowano mapowanie oferty.');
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
