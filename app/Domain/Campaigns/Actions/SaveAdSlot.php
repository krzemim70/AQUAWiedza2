<?php

namespace App\Domain\Campaigns\Actions;

use App\Domain\Campaigns\Data\AdSlotData;
use App\Domain\Campaigns\Models\AdSlot;
use App\Domain\Campaigns\Models\AdSlotMode;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Zapisuje ustawienia slotu reklamowego (tryb, aktywność i zaufany kod sieci zewnętrznej) z wpisem w audycie. */
class SaveAdSlot
{
    public function handle(User $actor, AdSlot $slot, AdSlotData $data): AdSlot
    {
        Gate::forUser($actor)->authorize('update', $slot);

        $name = $data->name !== null && trim($data->name) !== '' ? trim($data->name) : $slot->name;
        $externalProvider = $data->externalProvider !== null && trim($data->externalProvider) !== ''
            ? trim($data->externalProvider)
            : null;
        $externalHtml = $data->externalHtml !== null && trim($data->externalHtml) !== ''
            ? trim($data->externalHtml)
            : null;

        Validator::make([
            'name' => $name,
            'mode' => $data->mode->value,
            'active' => $data->active,
            'external_provider' => $externalProvider,
            'external_html' => $externalHtml,
        ], [
            'name' => ['required', 'string', 'max:120'],
            'mode' => ['required', Rule::in(array_map(fn (AdSlotMode $mode): string => $mode->value, AdSlotMode::cases()))],
            'active' => ['boolean'],
            'external_provider' => ['nullable', 'string', 'max:120'],
            'external_html' => [
                'nullable',
                'string',
                'max:20000',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && str_contains($value, '<?')) {
                        $fail('Kod zewnętrzny nie może zawierać znaczników PHP.');
                    }
                },
            ],
        ], [], [
            'name' => 'nazwa slotu',
            'mode' => 'tryb wyświetlania',
            'active' => 'aktywność slotu',
            'external_provider' => 'dostawca sieci zewnętrznej',
            'external_html' => 'kod zewnętrzny',
        ])->validate();

        return DB::transaction(function () use ($actor, $slot, $name, $data, $externalProvider, $externalHtml): AdSlot {
            $slot = AdSlot::lockForUpdate()->findOrFail($slot->id);

            $before = [
                'name' => $slot->name,
                'mode' => $slot->mode->value,
                'active' => $slot->active,
                'external_provider' => $slot->external_provider,
                'has_external_html' => $slot->external_html !== null && $slot->external_html !== '',
                'external_html_sha256' => $slot->external_html !== null ? hash('sha256', $slot->external_html) : null,
            ];

            $slot->forceFill([
                'name' => $name,
                'mode' => $data->mode,
                'active' => $data->active,
                'external_provider' => $externalProvider,
                'external_html' => $externalHtml,
                'updated_by' => $actor->id,
            ])->save();

            activity('campaigns')
                ->performedOn($slot)
                ->causedBy($actor)
                ->event('ad_slot_updated')
                ->withProperties([
                    'code' => $slot->code,
                    'before' => $before,
                    'after' => [
                        'name' => $slot->name,
                        'mode' => $slot->mode->value,
                        'active' => $slot->active,
                        'external_provider' => $slot->external_provider,
                        'has_external_html' => $slot->external_html !== null && $slot->external_html !== '',
                        'external_html_sha256' => $slot->external_html !== null ? hash('sha256', $slot->external_html) : null,
                    ],
                ])
                ->log('Zaktualizowano slot reklamowy.');

            return $slot->refresh();
        });
    }
}
