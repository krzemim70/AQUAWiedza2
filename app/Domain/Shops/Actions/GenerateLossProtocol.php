<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\GenerateLossProtocolData;
use App\Domain\Shops\Data\LossProtocol;
use App\Domain\Shops\Data\LossProtocolLine;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\StockLoss;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Grupuje wpisy strat `shop_stock_losses` w numerowany Protokół strat (RW) placówki sklepu
 * z wyceną netto po cenach zakupu partii i operacyjnym zastrzeżeniem nieksięgowym.
 * Idempotentny dla już wygenerowanego zestawu wpisów o tym samym `protocol_no`.
 */
class GenerateLossProtocol
{
    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Shop $shop, GenerateLossProtocolData $data): LossProtocol
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $disposalNote = $data->disposalNote === null ? null : trim($data->disposalNote);
        $disposalNote = $disposalNote === '' ? null : $disposalNote;

        Validator::make([
            'loss_ids' => $data->lossIds,
            'disposal_note' => $disposalNote,
        ], [
            'loss_ids' => ['array'],
            'loss_ids.*' => ['integer', 'min:1'],
            'disposal_note' => ['nullable', 'string', 'max:255'],
        ], [], [
            'disposal_note' => 'opis utylizacji',
        ])->validate();

        return DB::transaction(function () use ($actor, $shop, $data, $disposalNote): LossProtocol {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            $location = Location::where('shop_id', $lockedShop->id)->find($data->locationId);
            if ($location === null) {
                throw ValidationException::withMessages(['location_id' => 'Wybrana placówka nie należy do tego sklepu.']);
            }

            $query = StockLoss::query()
                ->where('shop_id', $lockedShop->id)
                ->where('location_id', $location->id);

            $explicitIds = array_values(array_unique($data->lossIds));
            sort($explicitIds);

            if ($explicitIds !== []) {
                $query->whereIn('id', $explicitIds);
            } else {
                $query->whereNull('protocol_no');
                if ($data->from !== null) {
                    $query->where('occurred_at', '>=', Carbon::instance($data->from));
                }
                if ($data->to !== null) {
                    $query->where('occurred_at', '<=', Carbon::instance($data->to));
                }
            }

            $losses = $query->orderBy('id')->lockForUpdate()->get();

            if ($losses->isEmpty()) {
                throw ValidationException::withMessages([
                    'loss_ids' => 'Brak wpisów strat do ujęcia w protokole RW.',
                ]);
            }

            if ($explicitIds !== [] && $losses->count() !== count($explicitIds)) {
                throw ValidationException::withMessages([
                    'loss_ids' => 'Część wskazanych wpisów strat nie istnieje lub należy do innej placówki.',
                ]);
            }

            $existingProtocols = $losses->pluck('protocol_no')->unique()->values()->all();
            $alreadyGenerated = count($existingProtocols) === 1 && $existingProtocols[0] !== null;

            if (! $alreadyGenerated && $losses->contains(static fn (StockLoss $loss): bool => $loss->protocol_no !== null)) {
                throw ValidationException::withMessages([
                    'loss_ids' => 'Część wybranych wpisów strat należy już do innego protokołu RW.',
                ]);
            }

            $now = now();
            if ($alreadyGenerated) {
                $protocolNo = (string) $existingProtocols[0];
                $firstGeneratedAt = $losses->first()?->protocol_generated_at;
                $generatedAt = CarbonImmutable::instance($firstGeneratedAt ?? $now);
            } else {
                $protocolNo = $this->nextProtocolNumber($lockedShop->id, $now);
                $generatedAt = CarbonImmutable::instance($now);

                foreach ($losses as $loss) {
                    $loss->forceFill([
                        'protocol_no' => $protocolNo,
                        'protocol_generated_at' => $now,
                        'disposal_note' => $loss->disposal_note ?? $disposalNote,
                    ])->save();
                }

                activity()
                    ->causedBy($actor)
                    ->performedOn($lockedShop)
                    ->withProperties([
                        'protocol_no' => $protocolNo,
                        'location_id' => $location->id,
                        'losses_count' => $losses->count(),
                        'total_qty' => (int) $losses->sum('qty'),
                        'total_cost_net_grosze' => (int) $losses->sum('total_cost_net_grosze'),
                    ])
                    ->log("Wygenerowano protokół strat {$protocolNo}.");
            }

            $losses->load(['stockItem', 'batch']);

            $lines = [];
            $totalQty = 0;
            $totalNet = 0;

            foreach ($losses as $loss) {
                $item = $loss->stockItem;
                $batch = $loss->batch;
                $totalQty += $loss->qty;
                $totalNet += $loss->total_cost_net_grosze;

                $allocations = $loss->batch_allocations ?? [];

                $lines[] = new LossProtocolLine(
                    lossId: $loss->id,
                    stockItemId: $loss->stock_item_id,
                    itemName: $item->name,
                    variant: $item->variant,
                    unit: $item->unit,
                    sourcePool: $loss->source_pool,
                    qty: $loss->qty,
                    reason: $loss->reason_code,
                    unitCostNetGrosze: $loss->unit_cost_net_grosze,
                    totalCostNetGrosze: $loss->total_cost_net_grosze,
                    batchId: $loss->batch_id,
                    batchCode: $batch?->batch_code ?? ($allocations[0]['batch_code'] ?? null),
                    originDocRef: $batch?->origin_doc_ref ?? ($allocations[0]['origin_doc_ref'] ?? null),
                    orderId: $loss->order_id,
                    note: $loss->note,
                    disposalNote: $loss->disposal_note,
                    occurredAt: CarbonImmutable::instance($loss->occurred_at),
                    batchAllocations: $allocations,
                );
            }

            return new LossProtocol(
                protocolNo: $protocolNo,
                shopId: $lockedShop->id,
                shopName: $lockedShop->name,
                shopNip: $lockedShop->nip,
                locationId: $location->id,
                locationName: $location->name,
                generatedAt: $generatedAt,
                totalQty: $totalQty,
                totalCostNetGrosze: $totalNet,
                lines: $lines,
            );
        });
    }

    private function nextProtocolNumber(int $shopId, Carbon $now): string
    {
        $timezone = (string) config('app.display_timezone', 'Europe/Warsaw');
        $local = $now->copy()->setTimezone($timezone);
        $prefix = sprintf('RW/%s/%s/', $local->format('Y'), $local->format('m'));

        $latest = StockLoss::query()
            ->where('shop_id', $shopId)
            ->where('protocol_no', 'like', $prefix.'%')
            ->max('protocol_no');

        $nextSeq = 1;
        if (is_string($latest) && str_starts_with($latest, $prefix)) {
            $tail = substr($latest, strlen($prefix));
            if (ctype_digit($tail)) {
                $nextSeq = (int) $tail + 1;
            }
        }

        return $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
