<?php

namespace App\Domain\Aquarium\Actions;

use App\Domain\Aquarium\Access;
use App\Domain\Aquarium\Data\SupplyData;
use App\Domain\Aquarium\Models\SupplyUnit;
use App\Domain\Aquarium\Models\TankSupply;
use App\Domain\Aquarium\Validation;
use App\Domain\IdentityAccess\Models\Feature;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Contracts\StructuredSpecs;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Contracts\PublicShops;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Zapisuje nowy zapas preparatu lub karmy w zbiorniku; sprawdza obszar pielęgnacji, limit na zbiornik wg planu
 * oraz aktywność wskazanego preferowanego sklepu przez kontrakt Shops.
 */
class SaveSupply
{
    public function __construct(
        private Access $access,
        private Catalog $catalog,
        private Settings $settings,
        private PublicShops $shops,
        private ?StructuredSpecs $structuredSpecs = null,
    ) {}

    public function handle(User $actor, int $tankId, SupplyData $data): TankSupply
    {
        $catalogId = trim($data->catalogId);
        $spec = $data->useVerifiedDosage && $catalogId !== ''
            ? $this->specs()->find(Area::Care, $catalogId)
            : null;

        $specDoseAmount = $spec !== null
            && isset($spec->attributes['dose_amount'])
            && is_numeric($spec->attributes['dose_amount'])
            && (float) $spec->attributes['dose_amount'] > 0.0
            ? (float) $spec->attributes['dose_amount']
            : null;
        $specUnit = $spec !== null && isset($spec->attributes['unit']) && is_string($spec->attributes['unit'])
            ? $spec->attributes['unit']
            : null;

        $unitInput = trim($data->unit);
        if ($unitInput === '' && $specUnit !== null) {
            $unitInput = $specUnit;
        }

        $doseAmountInput = $data->doseAmount !== null && trim($data->doseAmount) !== ''
            ? $this->normalizeDecimal($data->doseAmount)
            : null;
        $manualReminderInput = $data->manualReminderOn !== null && trim($data->manualReminderOn) !== ''
            ? trim($data->manualReminderOn)
            : null;

        $doseRule = $data->useVerifiedDosage
            ? ['nullable', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999']
            : ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999'];

        $validated = Validation::validate([
            'catalog_id' => $catalogId,
            'unit' => $unitInput,
            'package_amount' => $this->normalizeDecimal($data->packageAmount),
            'remaining_amount' => $data->remainingAmount !== null && trim($data->remainingAmount) !== ''
                ? $this->normalizeDecimal($data->remainingAmount)
                : null,
            'dose_amount' => $doseAmountInput,
            'dose_per_liters' => $data->dosePerLiters !== null && trim($data->dosePerLiters) !== ''
                ? $this->normalizeDecimal($data->dosePerLiters)
                : null,
            'interval_days' => $data->intervalDays,
            'manual_reminder_on' => $manualReminderInput,
            'preferred_shop_id' => $data->preferredShopId,
        ], [
            'catalog_id' => ['required', 'string', 'max:64'],
            'unit' => ['required', 'in:'.implode(',', array_column(SupplyUnit::cases(), 'value'))],
            'package_amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999'],
            'remaining_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:999999'],
            'dose_amount' => $doseRule,
            'dose_per_liters' => ['nullable', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999'],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'manual_reminder_on' => ['nullable', 'date_format:Y-m-d'],
            'preferred_shop_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'catalog_id' => 'preparat lub karma',
            'unit' => 'jednostka',
            'package_amount' => 'wielkość opakowania',
            'remaining_amount' => 'pozostała ilość',
            'dose_amount' => 'dawka / porcja',
            'dose_per_liters' => 'na ile litrów',
            'interval_days' => 'co ile dni',
            'manual_reminder_on' => 'ręczny termin przypomnienia',
            'preferred_shop_id' => 'preferowany sklep',
        ]);

        if ($this->catalog->labels(Area::Care, [$catalogId]) === []) {
            throw ValidationException::withMessages(['catalog_id' => 'Wybierz preparat lub karmę z katalogu pielęgnacji.']);
        }

        $preferredShopId = $validated['preferred_shop_id'] !== null ? (int) $validated['preferred_shop_id'] : null;
        if ($preferredShopId !== null && ! $this->shops->isActive($preferredShopId)) {
            throw ValidationException::withMessages(['preferred_shop_id' => 'Wybierz aktywny sklep.']);
        }

        if ($data->useVerifiedDosage) {
            if ($spec !== null && $specDoseAmount !== null && $specUnit !== null) {
                $doseAmount = number_format($specDoseAmount, 2, '.', '');
                $dosePerLiters = isset($spec->attributes['dose_per_liters']) && is_numeric($spec->attributes['dose_per_liters'])
                    ? number_format((float) $spec->attributes['dose_per_liters'], 2, '.', '')
                    : null;
                $specIntervalDays = isset($spec->attributes['interval_days']) && is_int($spec->attributes['interval_days'])
                    ? $spec->attributes['interval_days']
                    : null;
                $intervalDays = $validated['interval_days'] !== null
                    ? (int) $validated['interval_days']
                    : $specIntervalDays;
            } else {
                $doseAmount = null;
                $dosePerLiters = null;
                $intervalDays = null;
            }
        } else {
            $doseAmount = $validated['dose_amount'] !== null
                ? number_format((float) $validated['dose_amount'], 2, '.', '')
                : null;
            $dosePerLiters = $validated['dose_per_liters'] !== null
                ? number_format((float) $validated['dose_per_liters'], 2, '.', '')
                : null;
            $intervalDays = $validated['interval_days'] !== null ? (int) $validated['interval_days'] : null;
        }

        $remaining = $validated['remaining_amount'] ?? $validated['package_amount'];
        $openedAt = $data->openedAt !== null ? Carbon::instance($data->openedAt)->copy()->utc() : now()->utc();
        $manualReminderOn = is_string($validated['manual_reminder_on']) && $validated['manual_reminder_on'] !== ''
            ? $validated['manual_reminder_on']
            : null;

        return DB::transaction(function () use (
            $actor,
            $tankId,
            $catalogId,
            $validated,
            $remaining,
            $openedAt,
            $doseAmount,
            $dosePerLiters,
            $intervalDays,
            $manualReminderOn,
            $preferredShopId,
        ): TankSupply {
            $tank = $this->access->editableTank($actor, $tankId, Feature::TankSupplies, forUpdate: true);

            $rawLimit = $this->settings->get(SettingKey::Supplies)[$actor->tier()->value] ?? null;
            $limit = is_numeric($rawLimit) ? (int) $rawLimit : null;
            if (! $actor->is_admin && $limit !== null && $tank->supplies()->active()->count() >= $limit) {
                throw ValidationException::withMessages([
                    'supply' => "Limit aktywnych pozycji zapasów w zbiorniku na koncie Free wynosi {$limit}. Plan Pro (Fishroom) znosi limit zapasów oraz daje pełną historię i trendy pomiarów, przypomnienia i zbiorniki bez limitu.",
                ]);
            }

            return $tank->supplies()->create([
                'catalog_id' => $catalogId,
                'unit' => (string) $validated['unit'],
                'package_amount' => number_format((float) $validated['package_amount'], 2, '.', ''),
                'remaining_amount' => number_format((float) $remaining, 2, '.', ''),
                'balance_at' => $openedAt,
                'opened_at' => $openedAt,
                'dose_amount' => $doseAmount,
                'dose_per_liters' => $dosePerLiters,
                'interval_days' => $intervalDays,
                'manual_reminder_on' => $manualReminderOn,
                'preferred_shop_id' => $preferredShopId,
            ]);
        }, attempts: 3);
    }

    private function specs(): StructuredSpecs
    {
        return $this->structuredSpecs ?? app(StructuredSpecs::class);
    }

    private function normalizeDecimal(string $value): string
    {
        return str_replace(',', '.', trim($value));
    }
}
