<x-filament-widgets::widget>
    @php
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
        $isQueued = $latest !== null && $latest->isQueued();
    @endphp

    <x-filament::section
        heading="Pełny eksport danych sklepu (ZIP)"
        description="Pobierz wszystkie dane operacyjne sklepu (oferty, zamówienia, magazyn, dostawy, straty, spisy i przepływy) jako jedną paczkę ZIP z plikami CSV dla Excela."
    >
        <div
            @if ($isQueued) wire:poll.3s="$refresh" @endif
            class="flex flex-wrap items-center justify-between gap-4"
        >
            <div class="space-y-1 text-sm" role="status" aria-live="polite">
                @if ($errorMessage !== null)
                    <p class="font-medium text-danger-600" role="alert">{{ $errorMessage }}</p>
                @elseif ($isQueued)
                    <p class="font-medium text-warning-700">
                        Trwa generowanie archiwum ZIP… Otrzymasz powiadomienie, gdy paczka będzie gotowa.
                    </p>
                @elseif ($latest !== null && $latest->isDownloadable())
                    <p class="text-gray-700">
                        Ostatnia paczka (#{{ $latest->id }}) jest gotowa do pobrania do
                        <strong>{{ $latest->expires_at?->copy()->setTimezone($tz)->format('d.m.Y H:i') }}</strong>.
                    </p>
                @else
                    <p class="text-gray-600">
                        Zestawienie operacyjne — nie stanowi księgi podatkowej. Dostęp działa także w trybie „Tylko odczyt i eksport”.
                    </p>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-2">
                @if ($downloadUrl !== null)
                    <a
                        href="{{ $downloadUrl }}"
                        class="inline-flex min-h-11 items-center justify-center rounded-full bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                    >
                        Pobierz gotowe archiwum ZIP
                    </a>
                @endif

                <button
                    type="button"
                    wire:click="generateArchive"
                    wire:loading.attr="disabled"
                    @disabled($isQueued || $nextAvailableAt !== null)
                    class="inline-flex min-h-11 items-center justify-center rounded-full bg-gray-900 px-4 py-2 text-sm font-semibold text-white hover:underline disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                >
                    <span wire:loading.remove wire:target="generateArchive">Pobierz wszystkie dane (ZIP)</span>
                    <span wire:loading wire:target="generateArchive">Zlecanie…</span>
                </button>

                <a
                    href="{{ $exportPageUrl }}"
                    class="inline-flex min-h-11 items-center justify-center rounded-full border border-gray-400 bg-white px-4 py-2 text-sm font-semibold text-gray-900 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                >
                    Historia i szczegóły
                </a>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
