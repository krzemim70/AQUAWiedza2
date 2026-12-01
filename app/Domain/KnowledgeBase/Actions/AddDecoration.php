<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Batch;
use App\Domain\KnowledgeBase\Models\Entry;
use App\Domain\KnowledgeBase\Models\Record;
use App\Domain\KnowledgeBase\Models\RegistryEntry;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AddDecoration
{
    public function __construct(private ActivateBatch $activate) {}

    public function handle(User $actor, string $id, string $name, string $kind): void
    {
        Gate::forUser($actor)->authorize('manage-knowledge');
        $name = trim($name);
        Validator::make(compact('id', 'name', 'kind'), [
            'id' => ['required', 'regex:/^DK[0-9]{1,62}$/D'],
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::in(Area::DECORATION_KINDS)],
        ])->validate();

        DB::transaction(function () use ($actor, $id, $name, $kind): void {
            $batch = Batch::query()->active()->lockForUpdate()->first()
                ?? throw new DomainException('Najpierw aktywuj partię katalogu.');
            $key = ['area' => Area::Decorations->value, 'legacy_id' => $id];
            if (RegistryEntry::where($key)->exists()) {
                throw new DomainException('Ten identyfikator jest już w rejestrze.');
            }
            RegistryEntry::create($key + ['status' => RegistryEntry::ACTIVE, 'source_status' => 'redakcja']);
            $record = Record::create($key);
            $counts = $batch->counts;
            $counts['decorations'] = ($counts['decorations'] ?? 0) + 1;
            $next = Batch::create([
                'state' => Batch::PENDING, 'counts' => $counts, 'files' => $batch->files,
                'errors' => [], 'created_by' => $actor->id,
            ]);
            $columns = ['record_id', 'position', 'name_pl', 'name_latin', 'product_name', 'fields', 'tokens', 'search_text', 'created_at', 'updated_at'];
            DB::table('catalog_entries')->insertUsing(
                [...$columns, 'batch_id'],
                DB::table('catalog_entries')->where('batch_id', $batch->id)->select($columns)->selectRaw('? as batch_id', [$next->id]),
            );
            Entry::create([
                'record_id' => $record->id,
                'batch_id' => $next->id,
                'position' => $counts['decorations'],
                'product_name' => $name,
                'fields' => ['id' => $id, 'produkt' => $name, 'rodzaj' => $kind],
                'tokens' => ['rodzaj' => [$kind]],
                'search_text' => Catalog::fold("$kind $name"),
            ]);
            $this->activate->handle($next, $actor);
            activity()->performedOn($record)->causedBy($actor)->log('Dodano dekorację.');
        }, attempts: 3);
    }
}
