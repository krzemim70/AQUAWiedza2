<section aria-label="Scena akwarium" x-data="creatorStage" x-effect="refresh()" class="mb-5">
    <h2 class="text-lg font-bold">Podgląd akwarium 3D</h2>
    <div class="creator-stage" :class="{ 'creator-stage-ready': ready }">
        <div x-ref="viewport" class="creator-stage-viewport" aria-hidden="true" x-show="ready"></div>
        <p x-show="failed" x-cloak role="status">Widok statyczny · podgląd 3D jest niedostępny.</p>
        <p x-text="dimensionLabel"></p>
        <p>Woda · podłoże początkowe z piasku</p>
        <template x-if="sand?.attributionRequired">
            <p x-text="[sand.author, sand.source, sand.licence === 'cc_by_4' ? 'CC BY 4.0' : ''].filter(Boolean).join(' · ')"></p>
        </template>
        <div x-show="ready" x-cloak class="flex flex-wrap gap-2 my-3" role="group" aria-label="Sterowanie sceną">
            @foreach (['front' => 'Przód', 'perspective' => 'Perspektywa', 'top' => 'Góra'] as $key => $label)
                <button type="button" class="creator-pill min-h-11" :aria-pressed="view === '{{ $key }}'" @click="view = '{{ $key }}'">{{ $label }}</button>
            @endforeach
            <button type="button" class="creator-pill min-h-11" :aria-pressed="paused" @click="paused = !paused">Wstrzymaj ruch</button>
        </div>
        <h3>Elementy sceny</h3>
        <p x-show="cards.length === 0">Pusty zbiornik z piaskiem</p>
        <ul class="space-y-2">
            <template x-for="item in cards" :key="item.area + item.id">
                <li :data-area="item.kind === 'Ryba' ? 'fish' : item.area" :data-zone="item.zone ?? ''">
                    <span x-text="(item.name ?? item.id) + ' · ' + item.qty + ' szt.'"></span>
                    <span x-show="item.area === 'fauna'" x-text="' · Strefa pływania — ' + (bundle?.dicts.zones[item.zone] ?? 'brak danych')"></span>
                    @include('creator._card-photo')
                </li>
            </template>
        </ul>
    </div>
</section>
