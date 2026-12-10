<x-filament-widgets::widget>
    @if ($hiddenCount > 0)
        <div role="alert" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="space-y-1">
                    <p class="font-semibold">
                        Ukryte oferty z odbiorem osobistym ({{ $hiddenCount }}): uzupełnij dane placówki
                    </p>
                    <p>
                        Oferty tylko do odbioru osobistego nie wyświetlają się w katalogu, dopóki placówka nie ma pełnego adresu (ulica z numerem, kod pocztowy NN-NNN, miasto) oraz współrzędnych.
                    </p>
                    @if ($locations !== [])
                        <ul class="list-disc pl-5">
                            @foreach ($locations as $loc)
                                <li>{{ $loc['name'] }} ({{ $loc['city'] }}): ukrytych ofert {{ $loc['count'] }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
                @if ($locationsUrl !== null)
                    <a
                        href="{{ $locationsUrl }}"
                        class="inline-flex min-h-11 items-center rounded-lg bg-amber-900 px-4 py-2 font-medium text-white hover:bg-amber-800"
                    >
                        Uzupełnij dane placówki
                    </a>
                @endif
            </div>
        </div>
    @endif
</x-filament-widgets::widget>
