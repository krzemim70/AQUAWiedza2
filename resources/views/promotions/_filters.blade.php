<section aria-label="Filtrowanie promocji" class="mt-8">
    <x-card>
        <form method="GET" action="{{ $action }}" class="grid gap-4 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] md:items-end">
            <div class="field !m-0">
                <label for="promo-city">Miasto</label>
                <select id="promo-city" name="miasto" class="min-h-11">
                    <option value="wszystkie" @selected($selectedCityValue === 'wszystkie')>Cała Polska</option>
                    @foreach ($cities as $city)
                        <option value="{{ $city }}" @selected($selectedCityValue === $city)>{{ $city }}</option>
                    @endforeach
                </select>
            </div>

            <div class="field !m-0">
                <label for="promo-area">Obszar katalogu</label>
                <select id="promo-area" name="obszar" class="min-h-11">
                    <option value="" @selected($selectedArea === null)>Wszystkie obszary</option>
                    @foreach ($areas as $area)
                        <option value="{{ $area->value }}" @selected($selectedArea === $area)>{{ $area->label() }}</option>
                    @endforeach
                </select>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <x-button type="submit">
                    <x-heroicon-o-funnel class="icon" aria-hidden="true" />
                    Filtruj
                </x-button>
                @if ($selectedCity !== null || $selectedArea !== null)
                    <x-button variant="secondary" :href="$action.'?miasto=wszystkie'">Wyczyść</x-button>
                @endif
            </div>
        </form>
    </x-card>
</section>
