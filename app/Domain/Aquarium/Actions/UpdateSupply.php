<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Data\UpdateSupplyData;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Validation;
use App\Domain\Shops\Contracts\PublicShops;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Aktualizuje parametry własnej aktywnej pozycji zapasu bez nadpisywania zweryfikowanego dawkowania producenta. */
class UpdateSupply
{
    public function __construct(
        private Access $access,
        private PublicShops $shops,
    ) {}

    public function handle(User $actor, int $supplyId, UpdateSupplyData $data): TankSupply
    {
        $input = [];
        $rules = [];

        if ($data->hasPackageAmount) {
            $input['package_amount'] = $data->packageAmount !== null ? $this->normalizeDecimal($data->packageAmount) : null;
            $rules['package_amount'] = ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999'];
        }
        if ($data->hasRemainingAmount) {
            $input['remaining_amount'] = $data->remainingAmount !== null ? $this->normalizeDecimal($data->remainingAmount) : null;
            $rules['remaining_amount'] = ['required', 'numeric', 'min:0', 'decimal:0,2', 'max:999999'];
        }
        if ($data->hasIntervalDays) {
            $input['interval_days'] = $data->intervalDays;
            $rules['interval_days'] = ['nullable', 'integer', 'min:1', 'max:3650'];
        }
        if ($data->hasManualReminderOn) {
            $input['manual_reminder_on'] = $data->manualReminderOn !== null && trim($data->manualReminderOn) !== ''
                ? trim($data->manualReminderOn)
                : null;
            $rules['manual_reminder_on'] = ['nullable', 'date_format:Y-m-d'];
        }
        if ($data->hasPreferredShopId) {
            $input['preferred_shop_id'] = $data->preferredShopId;
            $rules['preferred_shop_id'] = ['nullable', 'integer', 'min:1'];
        }

        $validated = $rules === []
            ? []
            : Validation::validate($input, $rules, [
                'package_amount' => 'wielkość opakowania',
                'remaining_amount' => 'pozostała ilość',
                'interval_days' => 'co ile dni',
                'manual_reminder_on' => 'ręczny termin przypomnienia',
                'preferred_shop_id' => 'preferowany sklep',
            ]);

        if ($data->hasPreferredShopId && $validated['preferred_shop_id'] !== null) {
            $shopId = (int) $validated['preferred_shop_id'];
            if (! $this->shops->isActive($shopId)) {
                throw ValidationException::withMessages(['preferred_shop_id' => 'Wybierz aktywny sklep.']);
            }
        }

        return DB::transaction(function () use ($actor, $supplyId, $data, $validated): TankSupply {
            $supply = $this->access->editableSupply($actor, $supplyId, forUpdate: true);

            if ($supply->archived_at !== null) {
                throw ValidationException::withMessages(['supply' => 'Ta pozycja została zarchiwizowana.']);
            }

            if ($data->hasIntervalDays && $validated['interval_days'] !== null && $supply->dose_amount === null) {
                throw ValidationException::withMessages([
                    'interval_days' => 'Zapas bez zweryfikowanego dawkowania producenta nie obsługuje automatycznej prognozy. Ustaw ręczny termin przypomnienia.',
                ]);
            }

            if ($data->hasPackageAmount) {
                $supply->package_amount = number_format((float) $validated['package_amount'], 2, '.', '');
            }

            $openedAt = $data->hasOpenedAt && $data->openedAt !== null
                ? Carbon::instance($data->openedAt)->copy()->utc()
                : null;

            if ($data->hasOpenedAt) {
                if ($openedAt === null) {
                    throw ValidationException::withMessages(['opened_at' => 'Pole „Data otwarcia” musi być poprawną datą.']);
                }
                $supply->opened_at = $openedAt;
                if ($data->hasRemainingAmount || ! $supply->events()->exists()) {
                    $supply->balance_at = $openedAt;
                }
            }

            if ($data->hasRemainingAmount) {
                $supply->remaining_amount = number_format((float) $validated['remaining_amount'], 2, '.', '');
                if (! $data->hasOpenedAt) {
                    $supply->balance_at = now()->utc();
                }
            }

            if ($data->hasIntervalDays) {
                $supply->interval_days = $validated['interval_days'] !== null ? (int) $validated['interval_days'] : null;
            }

            if ($data->hasManualReminderOn) {
                $manualDate = is_string($validated['manual_reminder_on']) && $validated['manual_reminder_on'] !== ''
                    ? Carbon::createFromFormat('!Y-m-d', $validated['manual_reminder_on'], 'UTC')
                    : null;
                $supply->manual_reminder_on = $manualDate instanceof Carbon ? $manualDate : null;
            }

            if ($data->hasPreferredShopId) {
                $supply->preferred_shop_id = $validated['preferred_shop_id'] !== null
                    ? (int) $validated['preferred_shop_id']
                    : null;
            }

            $supply->save();

            return $supply->refresh();
        }, attempts: 3);
    }

    private function normalizeDecimal(string $value): string
    {
        return str_replace(',', '.', trim($value));
    }
}
