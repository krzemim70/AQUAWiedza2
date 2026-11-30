<?php

namespace App\Domain\KnowledgeBase\Actions;

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Domain\Notifications\Contracts\PanelAlerts;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Usuwa zdjęcie z katalogu z podaniem powodu; dla zdjęć od sklepów zapisuje odrzucenie i wysyła powiadomienie. */
class RemoveCatalogPhoto
{
    public function __construct(
        private ?CreatorBundle $creatorBundle = null,
        private ?PanelAlerts $alerts = null,
    ) {}

    public function handle(User $actor, Photo $photo, string $reason): void
    {
        Gate::forUser($actor)->authorize('manage-knowledge');

        $cleanReason = trim($reason);
        Validator::make(
            ['reason' => $cleanReason],
            ['reason' => ['required', 'string', 'min:2', 'max:500']],
            [
                'reason.required' => 'Podaj powód usunięcia zdjęcia.',
                'reason.min' => 'Powód usunięcia musi mieć co najmniej 2 znaki.',
            ],
        )->validate();

        DB::transaction(function () use ($actor, $photo, $cleanReason): void {
            $locked = Photo::query()->with('record.activeEntry')->lockForUpdate()->findOrFail($photo->id);
            $filePath = $locked->file_path;

            if ($locked->isFromShop()) {
                if ($locked->shop_status === ShopPhotoStatus::Rejected) {
                    throw ValidationException::withMessages(['photo' => ['To zdjęcie zostało już usunięte.']]);
                }

                $locked->forceFill([
                    'shop_status' => ShopPhotoStatus::Rejected,
                    'rejected_reason' => $cleanReason,
                    'rejected_at' => now(),
                    'rejected_by' => $actor->id,
                    'verified' => false,
                    'verified_at' => null,
                    'is_test' => false,
                    'file_path' => null,
                    'url' => null,
                ])->save();

                activity()->performedOn($locked->record)->causedBy($actor)->withProperties([
                    'photo' => $locked->id,
                    'shop_id' => $locked->shop_id,
                    'reason' => $cleanReason,
                ])->log('Usunięto zdjęcie od sklepu.');

                $label = $locked->record->activeEntry?->label() ?? $locked->record->legacy_id;
                if ($locked->shop_id !== null) {
                    ($this->alerts ?? app(PanelAlerts::class))->shopPhotoRejected($locked->shop_id, $locked->id, $label, $cleanReason);
                }
            } else {
                activity()->performedOn($locked->record)->causedBy($actor)->withProperties([
                    'photo' => $locked->id,
                    'reason' => $cleanReason,
                ])->log('Usunięto zdjęcie katalogu.');

                $locked->delete();
            }

            DB::afterCommit(function () use ($filePath): void {
                if (filled($filePath) && ! Photo::query()->where('file_path', $filePath)->exists()) {
                    Storage::disk('public')->delete((string) $filePath);
                }
                ($this->creatorBundle ?? app(CreatorBundle::class))->rebuild();
            });
        });
    }
}
