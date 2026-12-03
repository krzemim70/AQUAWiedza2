<?php

namespace App\Domain\Shops\Actions;

use App\Domain\IdentityAccess\Actions\ResolveAccess;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\Shops\Access;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Data\RecordCashflowEntryData;
use App\Domain\Shops\Models\CashflowDirection;
use App\Domain\Shops\Models\CashflowEntry;
use App\Domain\Shops\Models\Location;
use App\Domain\Shops\Models\Shop;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Ręczny zapis wpisu w operacyjnym rejestrze przychodów i kosztów sklepu
 * (np. rachunki za prąd, wodę, czynsz, ZUS, opakowania lub usługi).
 */
class RecordCashflowEntry
{
    public const MAX_AMOUNT_GROSZE = 100_000_000;

    public function __construct(
        private Access $access,
        private ResolveAccess $resolveAccess,
    ) {}

    public function handle(User $actor, Shop $shop, RecordCashflowEntryData $data): CashflowEntry
    {
        $decision = $this->resolveAccess->handle($actor, Feature::ShopBackofficeWrite, ['shop_id' => $shop->id]);
        $decision->allowed || throw new AuthorizationException($decision->message ?? 'Brak dostępu do zapisu w module magazynu.');
        $this->access->authorizeBackofficeWrite($actor, $shop);

        $description = trim($data->description);
        $idempotencyKey = self::nullableTrim($data->idempotencyKey);

        Validator::make([
            'amount_gross_grosze' => $data->amountGrossGrosze,
            'amount_net_grosze' => $data->amountNetGrosze,
            'description' => $description,
            'idempotency_key' => $idempotencyKey,
        ], [
            'amount_gross_grosze' => ['required', 'integer', 'min:1', 'max:'.self::MAX_AMOUNT_GROSZE],
            'amount_net_grosze' => ['nullable', 'integer', 'min:0', 'lte:amount_gross_grosze'],
            'description' => ['required', 'string', 'min:2', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'min:8', 'max:64'],
        ], [], [
            'amount_gross_grosze' => 'kwota brutto',
            'amount_net_grosze' => 'kwota netto',
            'description' => 'opis operacji',
        ])->validate();

        if ($data->category->isAutomaticOnly()) {
            throw ValidationException::withMessages([
                'category' => "Kategoria „{$data->category->label()}” powstaje wyłącznie automatycznie ze zdarzeń sprzedaży, zwrotów lub strat.",
            ]);
        }

        if ($data->direction === CashflowDirection::Income && in_array($data->category->value, ['electricity', 'water', 'rent', 'taxes_zus', 'packaging', 'stock_purchase'], true)) {
            throw ValidationException::withMessages([
                'category' => "Kategoria „{$data->category->label()}” jest kategorią kosztową.",
            ]);
        }

        return DB::transaction(function () use ($actor, $shop, $data, $description, $idempotencyKey): CashflowEntry {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeBackofficeWrite($actor, $lockedShop);

            if ($idempotencyKey !== null) {
                $existing = CashflowEntry::query()
                    ->where('shop_id', $lockedShop->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing !== null) {
                    return $existing->refresh();
                }
            }

            if ($data->locationId !== null) {
                $locationExists = Location::where('shop_id', $lockedShop->id)
                    ->whereKey($data->locationId)
                    ->exists();
                if (! $locationExists) {
                    throw ValidationException::withMessages([
                        'location_id' => 'Wybrana placówka nie należy do tego sklepu.',
                    ]);
                }
            }

            $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
            $now = now();
            $occurredOn = $data->occurredOn !== null
                ? Carbon::instance($data->occurredOn)->setTimezone($tz)->toDateString()
                : $now->copy()->setTimezone($tz)->toDateString();
            $dueOn = $data->dueOn !== null ? Carbon::instance($data->dueOn)->toDateString() : null;
            $paidAt = $data->paidAt !== null ? Carbon::instance($data->paidAt) : null;

            $netGrosze = $data->amountNetGrosze;
            $vatSummary = null;
            if ($data->vatRate !== null) {
                $netGrosze ??= VatCalculator::netFromGross($data->amountGrossGrosze, $data->vatRate);
                $vatSummary = [
                    $data->vatRate->value => [
                        'rate' => $data->vatRate->value,
                        'label' => $data->vatRate->label(),
                        'gross_grosze' => $data->amountGrossGrosze,
                        'net_grosze' => $netGrosze,
                        'vat_grosze' => $data->amountGrossGrosze - $netGrosze,
                    ],
                ];
            }

            $entry = CashflowEntry::create([
                'shop_id' => $lockedShop->id,
                'location_id' => $data->locationId,
                'direction' => $data->direction,
                'category' => $data->category,
                'amount_gross_grosze' => $data->amountGrossGrosze,
                'amount_net_grosze' => $netGrosze,
                'vat_rate' => $data->vatRate,
                'vat_summary' => $vatSummary,
                'occurred_on' => $occurredOn,
                'due_on' => $dueOn,
                'paid_at' => $paidAt,
                'source_type' => null,
                'source_id' => null,
                'description' => $description,
                'created_by' => $actor->id,
                'idempotency_key' => $idempotencyKey,
            ]);

            activity()
                ->causedBy($actor)
                ->performedOn($entry)
                ->withProperties([
                    'shop_id' => $lockedShop->id,
                    'direction' => $entry->direction->value,
                    'category' => $entry->category->value,
                    'amount_gross_grosze' => $entry->amount_gross_grosze,
                ])
                ->log("Zapisano wpis operacyjny: {$entry->category->label()}.");

            return $entry->refresh();
        });
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
