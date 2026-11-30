<section
    aria-label="Podgląd wyniku wyszukiwania"
    class="rounded-xl border border-gray-200 bg-white p-4 shadow-xs dark:border-gray-700 dark:bg-gray-900"
>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-2 text-xs text-gray-600 dark:border-gray-800 dark:text-gray-300">
        <span class="font-semibold uppercase tracking-wide">Podgląd wyniku wyszukiwania</span>
        @if ($indexable)
            <span class="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-0.5 font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                <x-heroicon-o-check-circle class="h-4 w-4" aria-hidden="true" />
                Indeksowanie włączone (seo.indexable = true)
            </span>
        @else
            <span class="inline-flex items-center gap-1 rounded-full bg-amber-50 px-2.5 py-0.5 font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">
                <x-heroicon-o-exclamation-triangle class="h-4 w-4" aria-hidden="true" />
                Indeksowanie wyłączone (APP_INDEXABLE=false — strony wysyłają noindex)
            </span>
        @endif
    </div>

    <div class="max-w-2xl space-y-1">
        <div class="text-xs text-gray-700 dark:text-gray-300">
            <span class="font-medium">{{ $siteName }}</span>
            <span class="mx-1" aria-hidden="true">·</span>
            <span class="break-all text-gray-500 dark:text-gray-400">{{ $canonicalUrl }}</span>
        </div>
        <div class="text-lg font-medium leading-snug text-blue-700 dark:text-blue-400">
            {{ $previewTitle }}
        </div>
        <p class="text-sm leading-relaxed text-gray-600 dark:text-gray-300">
            {{ $previewDescription }}
        </p>
    </div>

    <div class="mt-4 flex flex-wrap gap-4 border-t border-gray-100 pt-3 text-xs dark:border-gray-800">
        <div class="flex items-center gap-1.5 {{ $titleTooLong ? 'font-semibold text-amber-700 dark:text-amber-300' : 'text-gray-600 dark:text-gray-300' }}">
            @if ($titleTooLong)
                <x-heroicon-o-exclamation-triangle class="h-4 w-4 shrink-0" aria-hidden="true" />
            @endif
            <span>Tytuł: {{ $titleLength }} / 160 znaków</span>
            @if ($titleTooLong)
                <span>(zalecane maks. 60 — powyżej może zostać ucięty)</span>
            @endif
        </div>

        <div class="flex items-center gap-1.5 {{ $descriptionTooLong ? 'font-semibold text-amber-700 dark:text-amber-300' : 'text-gray-600 dark:text-gray-300' }}">
            @if ($descriptionTooLong)
                <x-heroicon-o-exclamation-triangle class="h-4 w-4 shrink-0" aria-hidden="true" />
            @endif
            <span>Opis: {{ $descriptionLength }} / 320 znaków</span>
            @if ($descriptionTooLong)
                <span>(zalecane maks. 160 — powyżej może zostać ucięty)</span>
            @endif
        </div>
    </div>
</section>
