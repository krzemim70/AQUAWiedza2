<?php

namespace App\Filament\Pages;

use App\Domain\KnowledgeBase\Actions\ApprovePhotos;
use App\Domain\KnowledgeBase\Actions\VerifyRecordSpec;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\KnowledgeBase\Models\RecordSpec;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\KnowledgeBase\Models\ShopPhotoStatus;
use App\Filament\Resources\Entries\EntryResource;
use App\Filament\Resources\RecordSpecs\RecordSpecResource;
use App\Filament\Support;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use UnitEnum;

/** Kolejka redakcyjna: specyfikacje w stanie szkicu oraz niezweryfikowane zdjęcia, z filtrem po typie rekordu. */
class VerificationQueue extends Page
{
    protected static ?string $title = 'Do weryfikacji';

    protected static ?string $navigationLabel = 'Do weryfikacji';

    protected static ?string $slug = 'do-weryfikacji';

    protected static string|UnitEnum|null $navigationGroup = 'Baza wiedzy';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?int $navigationSort = 6;

    protected static string|Htmlable|null $navigationBadgeTooltip = 'Szkice specyfikacji i niezweryfikowane zdjęcia';

    protected string $view = 'filament.pages.verification-queue';

    public string $area = '';

    public string $kind = 'all';

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', RecordSpec::class) || Gate::allows('viewAny', Photo::class);
    }

    public static function getNavigationBadge(): ?string
    {
        $specs = RecordSpec::query()->where('status', RecordSpecStatus::Draft->value)->count();
        $photos = self::basePhotosQuery()->count();
        $total = $specs + $photos;

        return $total > 0 ? (string) $total : null;
    }

    /** @return string|array<string>|null */
    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    /** @return array<string, string> */
    #[Computed]
    public function areaOptions(): array
    {
        return collect(Area::cases())
            ->mapWithKeys(fn (Area $area): array => [$area->value => $area->label()])
            ->all();
    }

    /** @return array{specs: int, photos: int} */
    #[Computed]
    public function counts(): array
    {
        return [
            'specs' => $this->specsQuery()->count(),
            'photos' => $this->photosQuery()->count(),
        ];
    }

    /** @return EloquentCollection<int, RecordSpec> */
    #[Computed]
    public function draftSpecs(): EloquentCollection
    {
        return $this->specsQuery()
            ->with('record.activeEntry')
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    /** @return EloquentCollection<int, Photo> */
    #[Computed]
    public function unverifiedPhotos(): EloquentCollection
    {
        return $this->photosQuery()
            ->with('record.activeEntry')
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    public function verifySpec(int $specId): void
    {
        $spec = RecordSpec::query()->findOrFail($specId);

        try {
            app(VerifyRecordSpec::class)->handle(Support::user(), $spec);
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->unique()->implode(' ');
            Notification::make()->danger()->title('Nie można zweryfikować specyfikacji')->body($message)->send();

            return;
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        unset($this->draftSpecs, $this->counts);
        Notification::make()->success()->title('Zweryfikowano specyfikację')->send();
    }

    public function verifyPhoto(int $photoId): void
    {
        $photo = Photo::query()->findOrFail($photoId);

        try {
            app(ApprovePhotos::class)->handle(Support::user(), [$photo->id], requireAttribution: true);
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->unique()->implode(' ');
            Notification::make()->danger()->title('Nie można zweryfikować zdjęcia')->body($message)->send();

            return;
        } catch (AuthorizationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return;
        }

        unset($this->unverifiedPhotos, $this->counts);
        Notification::make()->success()->title('Zweryfikowano zdjęcie')->send();
    }

    public function editSpecUrl(RecordSpec $spec): string
    {
        return RecordSpecResource::getUrl('edit', ['record' => $spec]);
    }

    public function viewEntryUrl(Photo $photo): ?string
    {
        $entry = $photo->record->activeEntry;

        return $entry !== null ? EntryResource::getUrl('view', ['record' => $entry]) : null;
    }

    /** @return Builder<RecordSpec> */
    private function specsQuery(): Builder
    {
        $selectedArea = Area::tryFrom($this->area);

        return RecordSpec::query()
            ->where('status', RecordSpecStatus::Draft->value)
            ->when(
                $selectedArea !== null,
                fn ($q) => $q->whereHas('record', fn ($r) => $r->where('area', $selectedArea->value)),
            );
    }

    /** @return Builder<Photo> */
    private function photosQuery(): Builder
    {
        $selectedArea = Area::tryFrom($this->area);

        return self::basePhotosQuery()
            ->when(
                $selectedArea !== null,
                fn ($q) => $q->whereHas('record', fn ($r) => $r->where('area', $selectedArea->value)),
            );
    }

    /** @return Builder<Photo> */
    private static function basePhotosQuery(): Builder
    {
        return Photo::query()
            ->where('verified', false)
            ->where(fn ($q) => $q
                ->whereNull('shop_status')
                ->orWhere('shop_status', '!=', ShopPhotoStatus::Rejected->value));
    }
}
