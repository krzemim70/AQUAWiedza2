<?php

namespace App\Livewire\Aquarium;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Calculators\SupplyForecast;
use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankSupplyEvent;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Domain\IdentityAccess\Actions\GetProTrialStatus;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Shops\Contracts\CustomerPurchases;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\PublicShops;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\OfferAvailability;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class TankSupplies extends Component
{
    #[Locked]
    public int $tankId;

    public function mount(int $tankId): void
    {
        $this->tankId = $tankId;
    }

    public function render(
        Access $access,
        Catalog $catalog,
        PublicOffers $offers,
        PublicShops $shops,
        CustomerPurchases $customerPurchases,
    ): View {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $tank = $access->tank($user, $this->tankId, Feature::TankSupplies);
        $rows = $tank->supplies()->active()->with('events')->orderBy('id')->get();
        /** @var list<string> $ids */
        $ids = $rows->pluck('catalog_id')->map(static fn (mixed $id): string => (string) $id)->unique()->values()->all();

        $names = $catalog->labels(Area::Care, $ids);
        $canOffers = $access->allows($user, Feature::PublicOffers);
        $canCart = $access->allows($user, Feature::ShopCart);
        $offersByRecord = $canOffers ? $offers->forRecords(Area::Care, $ids) : [];
        $lastPurchases = $customerPurchases->lastPurchasedForUser($user->id, Area::Care, $ids);
        $cityKey = OfferAvailability::cityKey($user->city);
        $shopNames = $shops->activeNames();
        $now = now()->utc();

        $items = [];
        foreach ($rows as $row) {
            $events = $row->events->map(static fn (TankSupplyEvent $e): array => [
                'occurred_at' => $e->occurred_at,
                'delta_amount' => (float) $e->delta_amount,
            ])->all();

            $projection = SupplyForecast::calculate(
                remainingAmount: (float) $row->remaining_amount,
                balanceAt: $row->balance_at,
                doseAmount: $row->dose_amount !== null ? (float) $row->dose_amount : null,
                dosePerLiters: $row->dose_per_liters !== null ? (float) $row->dose_per_liters : null,
                tankVolumeLiters: $tank->volume_liters,
                intervalDays: $row->interval_days,
                events: $events,
                now: $now,
            );

            $recordOffers = array_values(array_filter(
                $offersByRecord[$row->catalog_id] ?? [],
                static fn (PublicOffer $offer): bool => $offer->freeQty > 0,
            ));

            $lastPurchase = $lastPurchases[$row->catalog_id] ?? null;
            $lastPurchaseOffer = null;
            if ($lastPurchase !== null) {
                foreach ($recordOffers as $candidateOffer) {
                    if ($candidateOffer->id === $lastPurchase->offerId) {
                        $lastPurchaseOffer = $candidateOffer;
                        break;
                    }
                }
            }

            $preferredMissing = false;
            $reorderOffer = null;
            if ($row->preferred_shop_id !== null) {
                foreach ($recordOffers as $offer) {
                    if ($offer->shopId === $row->preferred_shop_id) {
                        $reorderOffer = $offer;
                        break;
                    }
                }
                if ($reorderOffer === null) {
                    $preferredMissing = true;
                    $reorderOffer = $lastPurchaseOffer ?? OfferAvailability::firstIn($recordOffers, $cityKey);
                }
            } else {
                $reorderOffer = $lastPurchaseOffer ?? OfferAvailability::firstIn($recordOffers, $cityKey);
            }

            $rowUpdate = Gate::forUser($user)->inspect('update', $row);

            $items[] = [
                'row' => $row,
                'name' => $names[$row->catalog_id] ?? null,
                'projection' => $projection,
                'reorderOffer' => $reorderOffer,
                'lastPurchase' => $lastPurchase,
                'lastPurchaseOffer' => $lastPurchaseOffer,
                'preferredMissing' => $preferredMissing,
                'readOnly' => ! $rowUpdate->allowed(),
                'readOnlyMessage' => $rowUpdate->message() ?? '',
            ];
        }

        $proposals = TankSupplyRestockProposal::ownedBy($user)
            ->pending()
            ->where(static function ($query) use ($tank): void {
                $query->whereNull('tank_id')->orWhere('tank_id', $tank->id);
            })
            ->orderBy('id')
            ->get();

        /** @var array<int, string> $ownTanks */
        $ownTanks = Tank::ownedBy($user)->orderBy('id')->pluck('name', 'id')->all();

        $query = request()->query('szukaj');
        $phrase = is_string($query) ? mb_substr(trim($query), 0, 100) : '';
        $limit = $access->supplyLimit($user);
        $tankUpdate = Gate::forUser($user)->inspect('update', $tank);

        return view('livewire.aquarium.tank-supplies', [
            'tank' => $tank,
            'items' => $items,
            'proposals' => $proposals,
            'ownTanks' => $ownTanks,
            'shopNames' => $shopNames,
            'units' => SupplyUnit::cases(),
            'canCart' => $canCart,
            'hasCity' => $cityKey !== null,
            'limit' => $limit,
            'atLimit' => $limit !== null && $rows->count() >= $limit,
            'tankReadOnly' => ! $tankUpdate->allowed(),
            'tankReadOnlyMessage' => $tankUpdate->message() ?? '',
            'proTrial' => app(GetProTrialStatus::class)->handle($user),
            'phrase' => $phrase,
            'results' => $phrase === '' ? [] : $catalog->search($phrase, [Area::Care]),
        ]);
    }
}
