<?php

namespace App\Domain\Shops\Jobs;

use App\Domain\Shops\Actions\ExportShopArchive;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Zadanie kolejki budujące pełne archiwum ZIP danych sklepu w tle. */
class BuildShopArchive implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public int $archiveId) {}

    public function handle(ExportShopArchive $export): void
    {
        $export->generate($this->archiveId);
    }

    public function failed(): void
    {
        app(ExportShopArchive::class)->fail(
            $this->archiveId,
            'Nie udało się wygenerować archiwum danych sklepu. Spróbuj ponownie później.',
        );
    }
}
