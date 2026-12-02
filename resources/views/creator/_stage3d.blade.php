<section aria-label="Scena akwarium" x-data="creatorStage" x-effect="refresh()" class="mb-5">
    <h2 class="text-lg font-bold">Podgląd akwarium 3D</h2>
    @if ($shopping)
        <button type="button" class="creator-add-btn min-h-11" @click="goToStep(6)">Zrealizuj to akwarium</button>
    @endif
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
                    <p x-show="futurePreview">Edycja składu lub położenia elementu przełączy okres na „Dziś”.</p>
                    <h3>Stan początkowy i warunki</h3>
                    <p x-show="simulationFields.length">Puste pole oznacza brak danych.</p>
                    <template x-for="{ group, fields } in simulationFields" :key="group">
                        <fieldset class="my-2 min-w-0">
                            <legend x-text="simulationGroup(group)"></legend>
                            <div class="flex flex-wrap gap-3">
                                <template x-for="field in fields" :key="field.id">
                                    <label class="grid min-w-0 gap-1">
                                        <span x-text="field.label"></span>
                                        <template x-if="field.type === 'boolean'">
                                            <select class="creator-pill min-h-11" :value="simulationInputValue(field)" @change="simulationInput(field, $el.value)">
                                                <option value="">Brak danych</option>
                                                <option value="true">Tak</option>
                                                <option value="false">Nie</option>
                                            </select>
                                        </template>
                                        <template x-if="field.type !== 'boolean'">
                                            <input class="creator-pill min-h-11 w-36" :type="field.type === 'number' ? 'number' : 'text'"
                                                :step="field.key === 'count' ? '1' : 'any'" :value="simulationInputValue(field)"
                                                @change="simulationInput(field, $el.value)">
                                        </template>
                                    </label>
                                </template>
                            </div>
                        </fieldset>
                    </template>
                    <h3>Wyniki dla wybranego okresu</h3>
                    <p role="status" aria-atomic="true" x-text="simulationStatus"></p>
                    <ul>
                        <template x-for="row in simulationRows" :key="row.subject + ':' + row.feature">
                            <li>
                                <span x-text="simulationName(row.subject) + ' · ' + ({maturation: 'Dojrzewanie', growth: 'Wysokość', population: 'Liczebność prognozowana', zone: 'Strefa', schooling: 'Stadność'})[row.feature] + ': ' + simulationValue(row.value) + (row.value !== null && row.unit ? ' ' + row.unit : '')"></span>
                                <span x-show="row.explanation" x-text="' · ' + row.explanation"></span>
                                <template x-if="row.feature === 'growth'">
                                    <div>
                                        <p x-text="growthPreviewNote(row)" x-show="growthPreviewNote(row)"></p>
                                        <label class="grid w-fit gap-1" x-show="!growthPreviewNote(row) && row.value?.min < row.value?.max">
                                            Wysokość w kadrze
                                            <select class="creator-pill min-h-11" :value="simulationEnds[row.subject] ?? 'min'" @change="simulationEnds[row.subject] = $el.value">
                                                <option value="min" x-text="'Dolna granica · ' + row.value?.min + ' cm'"></option>
                                                <option value="max" x-text="'Górna granica · ' + row.value?.max + ' cm'"></option>
                                            </select>
                                        </label>
                                    </div>
                                </template>
                                <details>
                                    <summary class="min-h-6">Dlaczego?</summary>
                                    <p x-show="!row.evidence.length">Brak danych źródłowych dla wyniku.</p>
                                    <ul x-show="row.evidence.length">
                                        <template x-for="(evidence, index) in row.evidence" :key="index">
                                            <li>
                                                <p x-text="evidence.source"></p>
                                                <template x-if="evidence.bandRange != null">
                                                    <p x-text="'Pasmo w tabeli: ' + evidence.bandRange"></p>
                                                </template>
                                                <blockquote x-text="evidence.quote"></blockquote>
                                                <template x-if="evidence.fact">
                                                    <dl>
                                                        <dt>Partia</dt><dd x-text="evidence.fact.batchId"></dd>
                                                        <dt>Stan początkowy</dt><dd x-text="simulationConstraints(evidence.fact.initial, evidence.fact.labels) || 'Dowolny'"></dd>
                                                        <dt>Warunki zastosowania</dt><dd x-text="simulationConstraints(evidence.fact.conditions, evidence.fact.labels) || 'Bez ograniczeń w źródle'"></dd>
                                                    </dl>
                                                </template>
                                            </li>
                                        </template>
                                    </ul>
                                </details>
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
                        :data-zone="fishZone(object.catalogId) ?? ''" :data-x="object.x" :data-z="object.z" :data-rotation="object.rotationDeg">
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
                        @if ($simulation)
                            <p x-show="object.area === 'fauna'" x-text="fishBehavior(object.catalogId)"></p>
                        @endif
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
                <li :data-stage-card="!scene" :data-area="item.kind === 'Ryba' ? 'fish' : item.area" :data-zone="extendedStage ? '' : (item.zone ?? '')">
                    <span x-text="(item.name ?? item.id) + ' · ' + item.qty + ' szt.'"></span>
                    <span x-show="scene"> · Nierozmieszczone</span>
                    @if ($simulation)
                        <p x-show="item.area === 'fauna'" x-text="fishBehavior(item.id)"></p>
                    @else
                        <span x-show="item.area === 'fauna'" x-text="' · Strefa pływania — ' + (bundle?.dicts.zones[item.zone] ?? 'brak danych')"></span>
                    @endif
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
