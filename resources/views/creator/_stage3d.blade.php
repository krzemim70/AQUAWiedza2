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
                <button type="button" class="creator-pill min-h-11" :aria-pressed="(scene?.camera ?? view) === '{{ $key }}'" @click="scene ? setPresentation('camera', '{{ $key }}') : (view = '{{ $key }}')">{{ $label }}</button>
            @endforeach
            <button type="button" class="creator-pill min-h-11" :aria-pressed="paused" @click="paused = !paused">Wstrzymaj ruch</button>
        </div>
        @if ($extendedStage)
            <div x-show="scene" x-cloak class="my-3 flex flex-wrap gap-3">
                <label class="grid gap-1">
                    Światło
                    <select class="creator-pill min-h-11" :value="scene?.light" @change="setPresentation('light', $el.value)">
                        <option value="auto">Cykl podglądu</option>
                        <option value="day">Dzień</option>
                        <option value="night">Noc</option>
                    </select>
                </label>
                <label class="grid gap-1">
                    Okres
                    <select class="creator-pill min-h-11" :value="scene?.period" @change="setPresentation('period', $el.value)">
                        <option value="today">Dziś</option>
                        <option value="threeMonths">Za 3 miesiące</option>
                        <option value="year">Za rok</option>
                    </select>
                </label>
            </div>
            @if ($simulation)
                <section x-show="scene" x-cloak aria-label="Podgląd zmian w czasie">
                    <h3>Stan początkowy i warunki</h3>
                    <p>Puste pole oznacza brak danych.</p>
                    <label class="grid gap-1">Stadium zbiornika <input class="creator-pill min-h-11" type="text" @input="simulationInput(simulationSubject('tank'), 'stage', $el.value)"></label>
                    <label class="grid gap-1">Amoniak (mg/l) <input class="creator-pill min-h-11" type="number" min="0" step="any" @input="simulationInput(simulationObservations, 'ammonia_mg_l', $el.value, true)"></label>
                    <label class="grid gap-1">Azotyny (mg/l) <input class="creator-pill min-h-11" type="number" min="0" step="any" @input="simulationInput(simulationObservations, 'nitrite_mg_l', $el.value, true)"></label>
                    <template x-for="item in items.filter(item => ['flora', 'fauna'].includes(item.area))" :key="item.area + ':' + item.id">
                        <fieldset class="my-2">
                            <legend x-text="simulationName(item.area + ':' + item.id)"></legend>
                            <template x-if="item.area === 'flora'"><div>
                                <label class="grid gap-1">Stadium początkowe <input class="creator-pill min-h-11" type="text" @input="simulationInput(simulationSubject(item.area + ':' + item.id), 'stage', $el.value)"></label>
                                <label class="grid gap-1">Wysokość początkowa (cm) <input class="creator-pill min-h-11" type="number" min="0" step="any" @input="simulationInput(simulationSubject(item.area + ':' + item.id), 'size_cm', $el.value, true)"></label>
                            </div></template>
                            <template x-if="item.area === 'fauna'"><label class="grid gap-1">Liczebność początkowa <input class="creator-pill min-h-11" type="number" min="0" step="1" @input="simulationInput(simulationSubject(item.area + ':' + item.id), 'count', $el.value, true)"></label></template>
                        </fieldset>
                    </template>
                    <template x-for="key in [...new Set((bundle?.simulationFacts ?? []).flatMap(fact => Object.keys(fact.conditions ?? {})))].filter(key => !['ammonia_mg_l', 'nitrite_mg_l'].includes(key))" :key="key">
                        <label class="grid gap-1"><span x-text="'Warunek: ' + key"></span><input class="creator-pill min-h-11" type="text" @input="simulationInput(simulationConditions, key, $el.value, $el.value !== '' && !Number.isNaN(Number($el.value)))"></label>
                    </template>
                    <h3>Wyniki dla wybranego okresu</h3>
                    <p>Wielkość na scenie pozostaje bez zmian: brak potwierdzonej skali wysokości zasobu.</p>
                    <p x-text="'Pokrycie: ' + simulationRows.filter(row => row.value !== null).length + ' z ' + simulationRows.length + ' cech'"></p>
                    <ul>
                        <template x-for="row in simulationRows" :key="row.subject + ':' + row.feature">
                            <li>
                                <span x-text="simulationName(row.subject) + ' · ' + ({maturation: 'Dojrzewanie', growth: 'Wzrost', population: 'Liczebność prognozowana', zone: 'Strefa', schooling: 'Grupowanie'})[row.feature] + ': ' + simulationValue(row.value) + (row.value !== null && row.unit ? ' ' + row.unit : '')"></span>
                                <span x-show="row.reason" x-text="' · ' + simulationReason(row.reason)"></span>
                                <details><summary>Dlaczego?</summary><p x-show="!row.evidence.length">Brak danych źródłowych dla wyniku.</p><template x-for="(evidence, index) in row.evidence" :key="index"><p x-text="[evidence.source, evidence.quote].filter(Boolean).join(' · ')"></p></template></details>
                            </li>
                        </template>
                    </ul>
                </section>
            @else
                <p x-show="scene && scene.period !== 'today'" x-cloak role="status">Wzrost w tym okresie — brak danych. Wielkość na podglądzie bez zmian.</p>
            @endif
        @endif
        <h3>Elementy sceny</h3>
        @if ($extendedStage)
            <div class="flex flex-wrap gap-2 my-3" role="group" aria-label="Historia edycji">
                <button type="button" class="creator-pill min-h-11" :disabled="!historyPast.length" @click="restoreEdit(historyPast, historyFuture)">Cofnij</button>
                <button type="button" class="creator-pill min-h-11" :disabled="!historyFuture.length" @click="restoreEdit(historyFuture, historyPast)">Ponów</button>
            </div>
            <button type="button" x-ref="addFirst" class="creator-pill min-h-11" @click="equipmentSection = 'decorations'; goToStep(4)">Dodaj pierwszy element</button>
        @endif
        <p x-show="!(scene?.objects.length || cards.length)">Pusty zbiornik z piaskiem</p>
        <ul class="space-y-2" x-ref="sceneList">
            @if ($extendedStage)
                <template x-for="(object, index) in scene?.objects ?? []" :key="object.instanceId">
                    <li data-stage-card x-data="{ failedUrl: null }"
                        :data-area="object.area === 'fauna' && sceneRecord(object)?.kind === 'Ryba' ? 'fish' : object.area"
                        :data-zone="sceneRecord(object)?.zone ?? ''" :data-x="object.x" :data-z="object.z" :data-rotation="object.rotationDeg">
                        <span class="text-sm" x-show="['decorations', 'flora'].includes(object.area) && ['missing', 'failed'].includes(assetStates[object.instanceId])">Zas&oacute;b sceny &mdash; brak danych lub nie uda&#322;o si&#281; go pobra&#263;.</span>
                        <template x-if="bundle?.assets?.[object.catalogId]?.glb">
                            <p class="text-sm">
                                <span x-show="!bundle.assets[object.catalogId].glb.scaleCm">Skala elementu &mdash; brak danych.</span>
                                <span x-show="bundle.assets[object.catalogId].glb.attributionRequired" x-text="[bundle.assets[object.catalogId].glb.author, bundle.assets[object.catalogId].glb.source, bundle.assets[object.catalogId].glb.licence].filter(Boolean).join(' / ')"></span>
                            </p>
                        </template>
                        <template x-if="object.area === 'flora' && bundle?.assets?.[object.catalogId]?.alpha?.attributionRequired">
                            <p class="text-sm" x-text="[bundle.assets[object.catalogId].alpha.author, bundle.assets[object.catalogId].alpha.source, bundle.assets[object.catalogId].alpha.licence].filter(Boolean).join(' / ')"></p>
                        </template>
                        <button type="button" class="creator-pill min-h-11" :aria-pressed="selectedId === object.instanceId"
                            @click="selectedId = object.instanceId; anchorStatus = ''; $nextTick(() => $refs.anchorEditor?.querySelector('input')?.focus())"
                            x-text="anchorLabel(object, index)"></button>
                        <template x-if="scenePhoto(object.catalogId) && failedUrl !== scenePhoto(object.catalogId).url">
                            <figure class="m-0">
                                <div class="creator-card-media">
                                    <img :src="scenePhoto(object.catalogId).url" alt="" loading="lazy" decoding="async" x-on:error="failedUrl = $el.getAttribute('src')">
                                </div>
                                <figcaption class="text-sm" x-show="scenePhoto(object.catalogId)?.attributionRequired">
                                    <span x-text="[scenePhoto(object.catalogId)?.author, scenePhoto(object.catalogId)?.source].filter(Boolean).join(' · ')"></span>
                                    <a x-show="scenePhoto(object.catalogId)?.licence === 'cc_by_4'" href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>
                                    · wycięto tło
                                </figcaption>
                            </figure>
                        </template>
                        <span x-show="!scenePhoto(object.catalogId) || failedUrl === scenePhoto(object.catalogId)?.url">Zdjęcie sceny — brak danych</span>
                    </li>
                </template>
            @endif
            <template x-for="item in cards" :key="item.area + ':' + item.id">
                <li :data-stage-card="!scene" :data-area="item.kind === 'Ryba' ? 'fish' : item.area" :data-zone="item.zone ?? ''">
                    <span x-text="(item.name ?? item.id) + ' · ' + item.qty + ' szt.'"></span>
                    <span x-show="scene"> · Nierozmieszczone</span>
                    <span x-show="item.area === 'fauna'" x-text="' · Strefa pływania — ' + (bundle?.dicts.zones[item.zone] ?? 'brak danych')"></span>
                    @include('creator._card-photo')
                </li>
            </template>
        </ul>
        @if ($extendedStage)
            <template x-if="selectedAnchor">
                <fieldset class="mt-4" x-ref="anchorEditor">
                    <legend>Położenie wybranej sztuki</legend>
                    <p>Współrzędne dna od 0 do 1. Na okrągłym dnie środek ma współrzędne 0,5 i 0,5.</p>
                    <div class="flex flex-wrap gap-3">
                        @foreach (['x' => 'Od lewej (X)', 'z' => 'Od przodu (Z)', 'rotationDeg' => 'Obrót na planie z góry (°)'] as $field => $label)
                            <label class="grid min-w-0 gap-1">
                                {{ $label }}
                                <input type="number" min="0" max="{{ $field === 'rotationDeg' ? 360 : 1 }}" step="any"
                                    class="creator-pill min-h-11 w-36"
                                    x-effect="$el.value = selectedAnchor?.{{ $field }} ?? ''"
                                    @change="setAnchor('{{ $field }}', $el)">
                            </label>
                        @endforeach
                    </div>
                    <button type="button" class="creator-pill min-h-11" @click="removeAnchor()">Usuń wybraną sztukę</button>
                    <p role="status" x-text="anchorStatus"></p>
                </fieldset>
            </template>
        @endif
    </div>
</section>
