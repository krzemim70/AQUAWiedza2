@push('styles')
    <style>
        .shop-archive {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.5rem;
            min-width: 0;
        }
        .shop-archive-card {
            background: #fff;
            border: 1px solid var(--color-line, #e3e9e7);
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem 1.5rem;
        }
        .shop-archive-banner {
            background: #fffbeb;
            border: 1px solid #b45309;
            border-radius: .85rem;
            padding: .9rem 1.1rem;
        }
        .shop-archive-banner--info {
            background: #f3f8f6;
            border-color: #176b68;
        }
        .shop-archive-banner--error {
            background: #fef2f2;
            border-color: #943432;
            color: #7f1d1d;
        }
        .shop-archive-actions {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
            align-items: center;
        }
        .shop-archive-btn {
            align-items: center;
            background: var(--color-ink, #14201f);
            border: 1px solid transparent;
            border-radius: 999px;
            color: #fff;
            cursor: pointer;
            display: inline-flex;
            font-size: .925rem;
            font-weight: 600;
            gap: .5rem;
            justify-content: center;
            min-height: 2.75rem;
            padding: .55rem 1.25rem;
            text-decoration: none;
        }
        .shop-archive-btn:hover {
            text-decoration: underline;
        }
        .shop-archive-btn:disabled {
            cursor: not-allowed;
            opacity: .6;
        }
        .shop-archive-btn--secondary {
            background: #fff;
            border-color: var(--color-muted, #566360);
            color: var(--color-ink, #14201f);
        }
        .shop-archive-btn--success {
            background: #176b68;
            color: #fff;
        }
        .shop-archive-meta {
            color: var(--color-muted, #566360);
            font-size: .9rem;
        }
        .shop-archive-list {
            display: grid;
            gap: .35rem;
            list-style: disc;
            padding-inline-start: 1.25rem;
        }
        .shop-archive-table-wrap {
            overflow-x: auto;
        }
        .shop-archive-table {
            border-collapse: collapse;
            text-align: left;
            width: 100%;
        }
        .shop-archive-table :is(th, td) {
            border-top: 1px solid var(--color-line, #e3e9e7);
            font-size: .875rem;
            padding: .65rem .6rem;
            vertical-align: top;
        }
        .shop-archive :focus-visible {
            outline: 3px solid var(--color-focus, #2f8f88);
            outline-offset: 3px;
        }
    </style>
@endpush

<x-filament-panels::page>
    @php
        $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
    @endphp

    <div class="shop-archive">
        <div class="shop-archive-banner" role="note">
            <strong>{{ $disclaimer }}</strong>
            Paczka ZIP zawiera dane operacyjne Twojego sklepu do przekazania biuru rachunkowemu lub przeniesienia do innego programu.
        </div>

        @if ($isExportOnly)
            <div class="shop-archive-banner shop-archive-banner--info" role="status" aria-live="polite">
                <strong>Tryb „Tylko odczyt i eksport”:</strong>
                zapisy w magazynie są wstrzymane, ale w dowolnej chwili możesz wygenerować i pobrać pełne archiwum danych sklepu.
            </div>
        @endif

        @if ($errorMessage !== null)
            <div class="shop-archive-banner shop-archive-banner--error" role="alert">
                {{ $errorMessage }}
            </div>
        @endif

        <section class="shop-archive-card" aria-labelledby="archive-generate-heading">
            <h2 id="archive-generate-heading" class="text-lg font-semibold">
                Generowanie pełnego archiwum danych
            </h2>

            <p class="shop-archive-meta">
                Plik archiwum jest zapisywany w prywatnym schowku i udostępniany wyłącznie właścicielowi sklepu przez podpisany link ważny przez
                <strong>{{ $retentionHours }} godz.</strong> Po upływie tego czasu plik jest automatycznie usuwany.
                Nową paczkę można wygenerować raz na <strong>{{ $cooldownMinutes }} min</strong>.
            </p>

            <ul class="shop-archive-list text-sm">
                <li>Oferty (z kodem EAN) oraz pełna historia cen regularnych i promocyjnych</li>
                <li>Zamówienia z pozycjami (z zachowaniem pseudonimizacji RODO) i wiadomości w zamówieniach</li>
                <li>Kartoteka magazynowa, dostawy (PZ) z pozycjami, partie, ruchy magazynowe i straty (RW)</li>
                <li>Inwentaryzacje (spisy z natury), przychody/rozchody (VAT) oraz sprzedaż z lady</li>
                <li>Plik <code>CZYTAJ-MNIE.txt</code> z listą plików i datą wygenerowania</li>
            </ul>

            <div class="shop-archive-actions">
                <button
                    type="button"
                    class="shop-archive-btn"
                    wire:click="generateArchive"
                    wire:loading.attr="disabled"
                    @disabled($waiting || $nextAvailableAt !== null)
                >
                    <span wire:loading.remove wire:target="generateArchive">Pobierz wszystkie dane (ZIP)</span>
                    <span wire:loading wire:target="generateArchive">Zlecanie eksportu…</span>
                </button>

                @if ($latest !== null && $latest->isDownloadable() && $latestDownloadUrl !== null)
                    <a href="{{ $latestDownloadUrl }}" class="shop-archive-btn shop-archive-btn--success">
                        Pobierz gotowe archiwum ZIP
                    </a>
                @endif

                @if ($waiting)
                    <button type="button" class="shop-archive-btn shop-archive-btn--secondary" wire:click="refreshStatus">
                        Odśwież stan
                    </button>
                @endif
            </div>

            <div
                @if ($waiting) wire:poll.3s="refreshStatus" @endif
                role="status"
                aria-live="polite"
                aria-atomic="true"
                class="shop-archive-meta"
            >
                @if ($waiting)
                    <p class="font-semibold text-amber-800">
                        Trwa generowanie archiwum ZIP w tle… Otrzymasz powiadomienie, gdy paczka będzie gotowa do pobrania.
                    </p>
                @elseif ($latest !== null && $latest->isDownloadable())
                    <p>
                        Ostatnia paczka (#{{ $latest->id }}) jest gotowa:
                        {{ $latest->files_count }} plików, {{ $latest->rows_count }} wierszy,
                        rozmiar {{ number_format(($latest->file_size_bytes ?? 0) / 1024, 1, ',', ' ') }} KB.
                        Link wygasa: <strong>{{ $latest->expires_at?->copy()->setTimezone($tz)->format('d.m.Y H:i') }}</strong>.
                    </p>
                @elseif ($latest !== null && $latest->isFailed())
                    <p class="text-red-800 font-medium">
                        Ostatnia próba generowania nie powiodła się: {{ $latest->error_message ?? 'błąd techniczny' }}.
                    </p>
                @elseif ($latest !== null && $latest->isExpired())
                    <p>Poprzednie archiwum wygasło i zostało przeznaczone do usunięcia. Możesz wygenerować nową paczkę.</p>
                @endif

                @if (! $waiting && $nextAvailableAt !== null)
                    <p class="mt-1">
                        Kolejną paczkę danych będzie można wygenerować po
                        <strong>{{ $nextAvailableAt->copy()->setTimezone($tz)->format('d.m.Y H:i') }}</strong>.
                    </p>
                @endif
            </div>
        </section>

        @if ($archives->isNotEmpty())
            <section class="shop-archive-card" aria-labelledby="archive-history-heading">
                <h2 id="archive-history-heading" class="text-base font-semibold">Ostatnie archiwa sklepu</h2>
                <div class="shop-archive-table-wrap" tabindex="0" role="region" aria-labelledby="archive-history-heading">
                    <table class="shop-archive-table">
                        <thead>
                            <tr>
                                <th scope="col">ID</th>
                                <th scope="col">Data zlecenia</th>
                                <th scope="col">Status</th>
                                <th scope="col">Zawartość</th>
                                <th scope="col">Ważność linku</th>
                                <th scope="col">Pobrania</th>
                                <th scope="col">Akcja</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($archives as $item)
                                @php
                                    $itemUrl = $downloadUrls[$item->id] ?? null;
                                @endphp
                                <tr>
                                    <th scope="row">#{{ $item->id }}</th>
                                    <td>{{ $item->created_at->copy()->setTimezone($tz)->format('d.m.Y H:i') }}</td>
                                    <td>
                                        @if ($item->isReady() && $item->isExpired())
                                            Wygasło
                                        @else
                                            {{ $item->state->label() }}
                                        @endif
                                    </td>
                                    <td>
                                        @if ($item->isReady())
                                            {{ $item->files_count }} plików · {{ $item->rows_count }} wierszy
                                            ({{ number_format(($item->file_size_bytes ?? 0) / 1024, 1, ',', ' ') }} KB)
                                        @elseif ($item->isFailed())
                                            {{ $item->error_message ?? 'Błąd generowania' }}
                                        @else
                                            W trakcie…
                                        @endif
                                    </td>
                                    <td>
                                        {{ $item->expires_at !== null ? $item->expires_at->copy()->setTimezone($tz)->format('d.m.Y H:i') : 'brak danych' }}
                                    </td>
                                    <td>{{ $item->downloads_count }}</td>
                                    <td>
                                        @if ($itemUrl !== null)
                                            <a href="{{ $itemUrl }}" class="shop-archive-btn shop-archive-btn--secondary">
                                                Pobierz ZIP
                                            </a>
                                        @else
                                            <span class="shop-archive-meta">brak danych</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>
</x-filament-panels::page>
