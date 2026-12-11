<?php

namespace App\View\Components;

use App\Domain\Advisor\Engine\GuideArea;
use App\Domain\Aquarium\Contracts\OwnTanks;
use App\Domain\Aquarium\Data\EquipmentData;
use App\Domain\Aquarium\Data\LivestockData;
use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Data\CatalogEntry;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Notifications\Contracts\Preferences;
use App\Domain\Notifications\Topic;
use App\Domain\Shops\Contracts\CustomerPurchases;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Contracts\RecordWatches;
use App\Domain\Shops\Data\PublicOffer;
use App\Domain\Shops\OfferAvailability;
use App\Http\AdvisorReturn;
use App\View\CatalogDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\Component;
use Illuminate\View\View;

class AdvisorCardActions extends Component
{
    public Area $area;

    /**
     * @param  list<PublicOffer>|null  $offers
     * @param  array<string, array{url: string, is_fallback: bool, is_test: bool, shop_name: string|null}>|null  $offerThumbnails
     */
    public function __construct(
        private Request $request,
        private Catalog $catalog,
        private PublicOffers $publicOffers,
        private OwnTanks $ownTanks,
        private ResolveAccess $access,
        private RecordWatches $recordWatches,
        private Preferences $preferences,
        GuideArea|Area $area,
        public string $id,
        public string $name,
        public string $variant,
        private ?CatalogEntry $entry = null,
        private ?array $offers = null,
        public ?int $preferredTank = null,
        public bool $productPage = false,
        public bool $nearbyOnly = false,
        private ?string $thumbnailUrl = null,
        private ?array $offerThumbnails = null,
        public ?string $createTankUrl = null,
    ) {
        $this->area = Area::from($area->value);
    }

    public function render(): View
    {
        $user = $this->request->user();
        $compact = $this->variant === 'compact';
        $offersOnly = $this->variant === 'offers';
        $offers = $this->access->handle($user, Feature::PublicOffers)->allowed
            ? ($this->offers ?? $this->publicOffers->forRecords($this->area, [$this->id])[$this->id] ?? [])
            : [];
        $cityKey = OfferAvailability::cityKey($user?->city);
        $cityLocalities = $cityKey !== null ? OfferAvailability::localitiesForCityKey($cityKey) : [];
        if ($this->nearbyOnly) {
            $offers = $cityKey === null ? [] : array_values(array_filter($offers,
                fn (PublicOffer $offer) => OfferAvailability::matchesOfferCity($offer, $cityKey, $cityLocalities)));
        }
        $availableOffer = OfferAvailability::firstIn($offers, null);
        $canWatch = $user !== null && $this->access->handle($user, Feature::RecordWatch)->allowed;
        $canStartWatch = ($canWatch || $user === null)
            && OfferAvailability::firstIn($offers, $cityKey, $cityLocalities) === null;
        $watchPending = $canWatch && $canStartWatch
            && $this->recordWatches->isPending($user->id, $this->area, $this->id);
        $shopCount = collect($offers)->unique('shopId')->count();
        $lastPurchasedOfferId = null;
        $lastPurchaseNote = null;
        $lastPurchaseUnavailable = null;
        if ($this->productPage && $user !== null) {
            $lastPurchase = app(CustomerPurchases::class)->lastPurchasedForUser($user->id, $this->area, [$this->id])[$this->id] ?? null;
            if ($lastPurchase !== null) {
                $purchasedDateLabel = $lastPurchase->purchasedAt
                    ->setTimezone((string) config('app.display_timezone', 'Europe/Warsaw'))
                    ->format('d.m.Y');
                $matchedIndex = null;
                foreach ($offers as $idx => $candidateOffer) {
                    if ($candidateOffer->id === $lastPurchase->offerId && $candidateOffer->freeQty > 0) {
                        $matchedIndex = $idx;
                        break;
                    }
                }

                if ($matchedIndex !== null) {
                    $matchedOffer = $offers[$matchedIndex];
                    unset($offers[$matchedIndex]);
                    $offers = [$matchedOffer, ...array_values($offers)];
                    $lastPurchasedOfferId = $matchedOffer->id;

                    $note = 'Ostatnio kupiono '.$purchasedDateLabel;
                    if ($matchedOffer->priceGrosze !== $lastPurchase->priceGrosze) {
                        $oldPrice = number_format($lastPurchase->priceGrosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
                        $newPrice = number_format($matchedOffer->priceGrosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
                        $note .= " (zmiana ceny: poprzednio {$oldPrice}, obecnie {$newPrice})";
                    }
                    $lastPurchaseNote = $note;
                } else {
                    $lastPurchaseUnavailable = "Ostatnio kupiona przez Ciebie oferta w sklepie {$lastPurchase->shopName} ({$purchasedDateLabel}) nie jest obecnie dostępna.";
                }
            }
        }
        $returnTo = AdvisorReturn::card($this->request->getRequestUri())
            ?? route('catalog.show', [$this->area->value, $this->id], absolute: false);
        $living = ! $compact && ! $offersOnly && in_array($this->area, [Area::Fauna, Area::Flora], true);
        $equipment = ! $compact && ! $offersOnly && $this->productPage && $this->area === Area::Equipment;
        $canAdd = $user !== null && ($living || $equipment)
            && $this->access->handle($user, Feature::TankView)->allowed
            && ($equipment || $this->access->handle($user, Feature::TankRanking)->allowed);
        $entry = $compact || $offersOnly ? null : ($this->entry ?? $this->catalog->find($this->area, $this->id));
        $fullDescription = $this->access->handle($user, Feature::TankHitDescription)->allowed;
        $thumbnailUrl = null;
        /** @var array<int, array{url: string|null, is_fallback: bool}> $resolvedOfferThumbnails */
        $resolvedOfferThumbnails = [];
        if (! $compact && $offers !== []) {
            $thumbMap = $this->offerThumbnails;
            if ($thumbMap === null && $this->thumbnailUrl === null) {
                $thumbMap = $this->catalog->offerThumbnails(
                    array_map(
                        static fn (PublicOffer $offer): array => [
                            'area' => $offer->area,
                            'legacy_id' => $offer->legacyId,
                            'shop_id' => $offer->shopId,
                        ],
                        $offers,
                    ),
                );
            }

            if ($thumbMap !== null) {
                foreach ($offers as $offer) {
                    $thumb = $thumbMap[$offer->area->value.':'.$offer->legacyId.':'.$offer->shopId] ?? null;
                    $resolvedOfferThumbnails[$offer->id] = [
                        'url' => $thumb['url'] ?? null,
                        'is_fallback' => $thumb['is_fallback'] ?? false,
                    ];
                }
            } elseif ($this->thumbnailUrl !== '') {
                $thumbnailUrl = $this->thumbnailUrl;
            }
        }

        return view('components.advisor-card-actions', [
            'compact' => $compact,
            'offersOnly' => $offersOnly,
            'hasCity' => $cityKey !== null,
            'guest' => $user === null,
            'offers' => $offers,
            'lastPurchasedOfferId' => $lastPurchasedOfferId,
            'lastPurchaseNote' => $lastPurchaseNote,
            'lastPurchaseUnavailable' => $lastPurchaseUnavailable,
            'availableOffer' => $availableOffer,
            'thumbnailUrl' => $thumbnailUrl,
            'offerThumbnails' => $resolvedOfferThumbnails,
            'canStartWatch' => $canStartWatch,
            'watchPending' => $watchPending,
            'watchEmailEnabled' => $watchPending && $this->preferences->allowsEmail($user->id, Topic::Availability),
            'shopCount' => $shopCount,
            'shopLabel' => match (true) {
                $shopCount === 1 => 'sklep',
                in_array($shopCount % 10, [2, 3, 4], true) && ! in_array($shopCount % 100, [12, 13, 14], true) => 'sklepy',
                default => 'sklepów',
            },
            'canCart' => $this->access->handle($user, Feature::ShopCart)->allowed,
            'returnTo' => $returnTo,
            'loginUrl' => route('login', ['wroc' => $returnTo]),
            'living' => $living,
            'equipment' => $equipment,
            'maxQuantity' => $equipment ? EquipmentData::MAX_QUANTITY : LivestockData::MAX_QUANTITY,
            'tanks' => collect($canAdd ? $this->ownTanks->names($user) : []),
            'canAdd' => $canAdd,
            'createTankUrl' => $this->createTankUrl ?? route('aquarium.index'),
            'requestKey' => $canAdd && $living ? (string) Str::uuid() : null,
            'description' => $entry === null ? '' : ($fullDescription ? CatalogDetails::description($entry) : CatalogDetails::preview($entry)),
            'fullDescription' => $fullDescription,
        ]);
    }
}
