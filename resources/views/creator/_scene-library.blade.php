<aside class="creator-scene-library" x-show="libraryOpen && !admire && sceneTab === 'add'" x-cloak aria-label="Biblioteka sceny">
    <div class="flex items-center justify-between gap-2">
        <h2 class="m-0 text-lg font-bold">Biblioteka</h2>
        <button type="button" class="creator-pill min-h-11 min-w-11" aria-label="Zamknij bibliotekę"
            @click="libraryOpen = false; $nextTick(() => $refs.openLibrary?.focus())">×</button>
    </div>
    <div class="creator-scene-categories" role="group" aria-label="Kategorie biblioteki">
        <template x-for="(label, key) in categories" :key="key">
            <button type="button" class="creator-pill" :aria-pressed="category === key"
                @click="category = key; libraryQuery = ''" x-text="label"></button>
        </template>
    </div>
    <fieldset class="creator-scene-finishes" x-show="category === 'backdrop'">
        <legend>Folia tła akwarium</legend>
        <div class="grid grid-cols-2 gap-2">
            @foreach (['black' => '#0b0d0c', 'navy' => '#0d1b2a', 'frosted' => '#eef2ee', 'clear' => 'transparent'] as $kind => $color)
                <button type="button" class="creator-pill" :aria-pressed="backdrop.kind === '{{ $kind }}'"
                    @click="selectBackdrop('{{ $kind }}')">
                    <span class="creator-foil-swatch" style="background-color: {{ $color }}" aria-hidden="true"></span>
                    <span x-text="backdropLabels.{{ $kind }}"></span>
                </button>
            @endforeach
        </div>
        <label class="flex min-h-11 items-center gap-2">
            <input type="checkbox" :checked="backdrop.sides" :disabled="backdrop.kind === 'clear'"
                @change="selectBackdrop(backdrop.kind, $el.checked)">
            Także boczne szyby
        </label>
    </fieldset>
    <fieldset class="creator-scene-finishes" x-show="category === 'ground'">
        <legend>Wygląd dna</legend>
        <div class="flex flex-wrap gap-2">
            <template x-for="(label, key) in groundLabels" :key="key">
                <button type="button" class="creator-pill" :aria-pressed="(scene?.ground ?? 'sand') === key"
                    @click="setFinish('ground', key)" x-text="label"></button>
            </template>
        </div>
    </fieldset>
    <div x-show="category !== 'backdrop'" class="creator-field min-w-0">
        <label for="creator-scene-search">Szukaj w bibliotece</label>
        <input id="creator-scene-search" type="search" class="min-h-11" x-model="libraryQuery">
    </div>
    <p x-show="category !== 'backdrop' && !loading && libraryItems.length === 0" role="status">Brak pozycji w katalogu.</p>
    <ul class="creator-scene-cards" x-show="category !== 'backdrop'">
        <template x-for="item in libraryItems" :key="item.area + ':' + item.id">
            <li class="creator-scene-card">
                @include('creator._card-photo')
                <strong x-text="item.name"></strong>
                <span x-show="item.area === 'flora'" class="text-sm">Model w przygotowaniu</span>
                <div class="flex flex-wrap gap-1">
                    <button type="button" class="creator-pill" @click="placeFromLibrary(item.area, item.id)"
                        :aria-label="'Dodaj: ' + item.name">Dodaj</button>
                    <span x-show="ready && item.kind !== 'Podłoża'" aria-hidden="true" class="creator-drag-handle"
                        :data-creator-place="item.area" :data-catalog-id="item.id">Przeciągnij</span>
                </div>
            </li>
        </template>
    </ul>
</aside>
