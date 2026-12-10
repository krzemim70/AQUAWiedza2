<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\CatalogEntryValidator;
use App\Domain\KnowledgeBase\Data\SaveCatalogEntryData;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Description;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RegistryEntry;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Tworzy lub aktualizuje rekord bazy wiedzy w aktywnej partii wraz z opisem, walidacją i wpisem w audycie. */
class SaveCatalogEntry
{
    public function __construct(
        private CatalogEntryValidator $validator,
        private ?CreatorBundle $creatorBundle = null,
    ) {}

    public function handle(User $actor, SaveCatalogEntryData $data, ?Entry $existing = null): Entry
    {
        if ($existing === null) {
            Gate::forUser($actor)->authorize('create', Entry::class);
        } else {
            Gate::forUser($actor)->authorize('update', $existing);
        }

        $effectiveData = $existing !== null
            ? new SaveCatalogEntryData(
                area: $existing->record->area,
                legacyId: $existing->record->legacy_id,
                namePl: $data->namePl,
                nameLatin: $data->nameLatin,
                productName: $data->productName,
                fields: $data->fields,
                descriptionBody: $data->descriptionBody,
                descriptionSourceRef: $data->descriptionSourceRef,
            )
            : $data;

        $normalized = $this->validator->validateAndNormalize($effectiveData);

        return DB::transaction(function () use ($actor, $effectiveData, $existing, $normalized): Entry {
            $batch = Batch::query()->active()->lockForUpdate()->first()
                ?? throw new DomainException('Najpierw aktywuj partię katalogu.');

            $isNew = $existing === null;

            if ($isNew) {
                $key = [
                    'area' => $effectiveData->area->value,
                    'legacy_id' => $normalized['legacy_id'],
                ];

                if (RegistryEntry::query()->where($key)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'legacy_id' => ['Ten identyfikator jest już w rejestrze i nie może zostać użyty ponownie.'],
                    ]);
                }

                RegistryEntry::create($key + [
                    'status' => RegistryEntry::ACTIVE,
                    'source_status' => 'redakcja',
                    'name' => $normalized['label'],
                ]);

                $record = Record::create($key);
                $maxPosition = Entry::query()->where('batch_id', $batch->id)->max('position');
                $nextPosition = (is_numeric($maxPosition) ? (int) $maxPosition : 0) + 1;

                $entry = Entry::create([
                    'batch_id' => $batch->id,
                    'record_id' => $record->id,
                    'position' => $nextPosition,
                    'name_pl' => $normalized['name_pl'],
                    'name_latin' => $normalized['name_latin'],
                    'product_name' => $normalized['product_name'],
                    'fields' => $normalized['fields'],
                    'tokens' => $normalized['tokens'],
                    'search_text' => $normalized['search_text'],
                ]);

                $counts = $batch->counts;
                $counts[$effectiveData->area->value] = ($counts[$effectiveData->area->value] ?? 0) + 1;
                $batch->update(['counts' => $counts]);
            } else {
                $entry = Entry::query()->lockForUpdate()->with('record')->findOrFail($existing->id);
                if ($entry->batch_id !== $batch->id) {
                    throw new DomainException('Można edytować wyłącznie rekordy z aktywnej partii katalogu.');
                }

                $entry->fill([
                    'name_pl' => $normalized['name_pl'],
                    'name_latin' => $normalized['name_latin'],
                    'product_name' => $normalized['product_name'],
                    'fields' => $normalized['fields'],
                    'tokens' => $normalized['tokens'],
                    'search_text' => $normalized['search_text'],
                ]);
                $entry->save();

                $record = $entry->record;
            }

            if ($normalized['description_body'] !== null) {
                Description::updateOrCreate(
                    ['record_id' => $record->id],
                    [
                        'body' => $normalized['description_body'],
                        'source_ref' => $normalized['description_source_ref'],
                        'edited_by' => $actor->id,
                        'edited_at' => now(),
                    ],
                );
            }

            activity('catalog_records')
                ->performedOn($record)
                ->causedBy($actor)
                ->event($isNew ? 'created' : 'updated')
                ->withProperties([
                    'area' => $record->area->value,
                    'legacy_id' => $record->legacy_id,
                    'label' => $normalized['label'],
                ])
                ->log($isNew ? 'Dodano rekord bazy wiedzy.' : 'Zaktualizowano rekord bazy wiedzy.');

            $batchId = $batch->id;
            DB::afterCommit(function () use ($batchId): void {
                Cache::forget("kb.category_field_map.batch.{$batchId}");
                ($this->creatorBundle ?? app(CreatorBundle::class))->rebuild();
            });

            return $entry->refresh()->load(['record', 'description']);
        }, attempts: 3);
    }
}
