<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Models\Description;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\TextNormalizer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Ręczna edycja opisu rekordu; kolejne importy jej nie nadpisują. */
class UpdateDescription
{
    public function handle(User $actor, Record $record, string $body, ?string $sourceRef): Description
    {
        Gate::forUser($actor)->authorize('manage-knowledge');

        $body = trim(TextNormalizer::normalize($body));
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Opis nie może być pusty.']);
        }

        $sourceRef = $sourceRef !== null ? TextNormalizer::normalize($sourceRef) : null;

        return DB::transaction(function () use ($actor, $record, $body, $sourceRef) {
            $description = Description::updateOrCreate(
                ['record_id' => $record->id],
                ['body' => $body, 'source_ref' => $sourceRef, 'edited_by' => $actor->id, 'edited_at' => now()],
            );
            activity()->performedOn($record)->causedBy($actor)->log('Zaktualizowano opis rekordu katalogu.');

            return $description;
        });
    }
}
