<?php

namespace App\Http\Controllers;

use App\Domain\KnowledgeBase\Actions\ReportShopPhoto;
use App\Domain\KnowledgeBase\Data\ReportShopPhotoData;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\PhotoReportReason;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportCatalogPhotoController
{
    public function __invoke(Request $request, Area $area, string $id, int $photo, ReportShopPhoto $report): RedirectResponse
    {
        $validated = $request->validateWithBag('photoReport', [
            'reason' => ['required', Rule::enum(PhotoReportReason::class)],
            'description' => ['nullable', 'string', 'max:1000'],
        ], [
            'reason.required' => 'Wybierz powód zgłoszenia.',
            'reason.enum' => 'Wybierz jeden z dostępnych powodów zgłoszenia.',
        ]);

        $report->handle(new ReportShopPhotoData(
            actor: $request->user(),
            area: $area,
            legacyId: $id,
            photoId: $photo,
            reason: PhotoReportReason::from((string) $validated['reason']),
            description: is_string($validated['description'] ?? null) ? $validated['description'] : null,
        ));

        return redirect()
            ->route('catalog.show', [$area->value, $id])
            ->with('photo_report_status', 'Dziękujemy. Zgłoszenie błędnego zdjęcia zostało zapisane.');
    }
}
