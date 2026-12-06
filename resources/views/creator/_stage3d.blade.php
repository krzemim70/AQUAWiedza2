<section aria-label="Scena akwarium" x-data="creatorStage" x-effect="refresh()" class="creator-scene-shell mb-5"
    @keydown.escape.window="stopAdmire()" :class="{ 'creator-admire': admire }">
    <div class="creator-scene-board" :class="{ 'creator-scene-editing': libraryOpen && !admire && sceneTab === 'add' }">
        @if ($extendedStage)
            @include('creator._scene-library')
        @endif
        <div class="creator-stage" :class="{ 'creator-stage-ready': ready }">
            <div class="creator-scene-frame" x-show="!(failed && (scene?.objects.length || cards.length))">
                @if ($openingImage !== null)
                    <img id="creator-opening" class="creator-stage-opening" src="{{ asset(ltrim($openingImage, '/')) }}"
                        width="960" height="600" alt="Pusty szklany zbiornik z jasnym piaskiem" fetchpriority="high" elementtiming="creator-opening">
                @endif
                <div x-ref="viewport" class="creator-stage-viewport" aria-hidden="true" x-show="ready"></div>
                @if ($extendedStage)
                    <div class="creator-scene-inspector" x-show="selectedAnchor && ready && !admire" x-cloak>
                        <strong x-text="sceneRecord(selectedAnchor ?? {})?.name ?? selectedAnchor?.catalogId"></strong>
                        <button type="button" class="creator-pill" x-show="selectedAnchor?.area !== 'fauna'" @click="setAnchor('rotationDeg', { valueAsNumber: (selectedAnchor.rotationDeg + 45) % 360 })">Obróć</button>
                        <button type="button" class="creator-pill" :disabled="!historyPast.length" @click="restoreEdit(historyPast, historyFuture)">Cofnij</button>
                        <button type="button" class="creator-pill" @click="removeAnchor()">Usuń</button>
                    </div>
                @endif
            </div>
            <p x-show="failed" x-cloak role="status" class="creator-notice">
                Widok statyczny. <span x-text="failureReason"></span>
            </p>
            <div x-show="ready" x-cloak class="creator-scene-toolbar" role="group" aria-label="Sterowanie sceną">
                <label x-show="!admire">
                    <span class="sr-only">Widok</span>
                    <select class="creator-pill" :value="scene?.camera ?? view"
                        @change="scene ? setPresentation('camera', $el.value) : (view = $el.value)">
                        <option value="front">Przód</option>
                        <option value="perspective">Perspektywa</option>
                        <option value="top">Góra</option>
                    </select>
                </label>
                @if ($simulation)
                    <label x-show="scene && !admire">
                        <span class="sr-only">Przewiń czas</span>
                        <select class="creator-pill" :value="scene?.period" @change="setPresentation('period', $el.value)">
                            <option value="today">Dziś</option>
                            <option value="threeMonths">Za 3 miesiące</option>
                            <option value="year">Za rok</option>
                        </select>
                    </label>
                @endif
                <button type="button" class="creator-pill" :aria-pressed="paused" @click="paused = !paused"><span x-text="paused ? 'Wznów' : 'Pauza'"></span><span class="sr-only" x-show="!paused"> · Wstrzymaj ruch</span></button>
                <button type="button" class="creator-add-btn" x-show="!admire" @click="startAdmire($el)">Podziwiaj</button>
                <button type="button" class="creator-pill" x-show="admire" x-ref="admireReturn" @click="stopAdmire()">Wróć do edycji</button>
            </div>
            <div class="flex flex-wrap items-center gap-2" x-show="!loading && !loadError" x-cloak>
                <button type="button" class="creator-pill min-h-11" @click="downloadPng()" :disabled="exportingPng || startingStage">Pobierz kadr PNG</button>
                <p role="status" x-text="pngStatus"></p>
            </div>
            @if ($extendedStage)
                <nav class="creator-scene-tabs" x-show="!admire" aria-label="Narzędzia kreatora">
                    @foreach (['add' => 'Dodaj', 'scene' => 'Scena', 'compare' => 'Porównaj', 'shopping' => 'Zakupy', 'save' => 'Zapisz'] as $key => $label)
                        <button type="button" class="creator-pill" :aria-pressed="sceneTab === '{{ $key }}'"
                            @click="openSceneTab('{{ $key }}', $el)">{{ $label }}</button>
                    @endforeach
                </nav>
                <div class="creator-scene-start" x-show="!libraryOpen && !admire && sceneTab === 'add'" x-cloak>
                    <strong x-show="!(scene?.objects.length || cards.length)">Dodaj pierwszy element</strong>
                    <div class="creator-scene-categories">
                        <template x-for="(label, key) in categories" :key="key">
                            <button type="button" class="creator-pill" @click="openLibrary(key, $el)" x-text="label"></button>
                        </template>
                    </div>
                </div>
            @endif
            <p class="creator-stage-dimensions" x-text="dimensionLabel"></p>
            @if ($shopping)
                <button type="button" class="creator-pill" x-show="!admire" @click="openSceneTab('shopping')">Zrealizuj to akwarium</button>
            @endif
            @if ($simulation)
                <p x-show="futurePreview" role="status" class="creator-stage-dimensions" x-text="simulationStatus"></p>
            @endif
        </div>
    </div>
    @if ($extendedStage)
        <div x-show="scene && !admire && (sceneTab === 'scene' || sceneTab === 'compare' || futurePreview)" x-cloak>
            <label class="inline-flex min-h-11 items-center gap-2" x-show="sceneTab === 'scene'">
                Światło
                <select class="creator-pill min-h-11" :value="scene?.light" @change="setPresentation('light', $el.value)">
                    <option value="auto">Automatyczne</option>
                    <option value="day">Dzień</option>
                    <option value="night">Noc</option>
                </select>
            </label>
            @if ($simulation)
                <details class="creator-scene-panel" x-show="scene" x-cloak :open="futurePreview">
                    <summary>Przewiń czas · warunki i wyniki</summary>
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
                </details>
            @else
                <p x-show="scene && scene.period !== 'today'" x-cloak role="status">Wzrost w tym okresie — brak danych. Wielkość na podglądzie bez zmian.</p>
            @endif
        </div>
    @endif
    <div class="creator-scene-panel" x-show="!admire && (!ready || !scene || sceneTab === 'scene')" x-cloak>
        <h3 tabindex="-1" x-ref="sceneListHeading">Elementy sceny</h3>
        @if ($extendedStage)
            <div class="flex flex-wrap gap-2 my-3" role="group" aria-label="Historia edycji">
                <button type="button" class="creator-pill min-h-11" :disabled="!historyPast.length" @click="restoreEdit(historyPast, historyFuture)">Cofnij</button>
                <button type="button" class="creator-pill min-h-11" :disabled="!historyFuture.length" @click="restoreEdit(historyFuture, historyPast)">Ponów</button>
            </div>
            <button type="button" x-ref="addFirst" class="creator-pill min-h-11" @click="openLibrary('decorations', $el)">Dodaj pierwszy element</button>
        @endif
        <p x-show="!(scene?.objects.length || cards.length)" x-text="emptySceneLabel"></p>
        <p x-show="scene" x-text="'Tło: ' + backdropLabels[backdrop.kind] + (backdrop.sides ? ' · także boczne szyby' : '')"></p>
        <ul class="space-y-2" x-ref="sceneList">
            @if ($extendedStage)
                <template x-for="(object, index) in scene?.objects ?? []" :key="object.instanceId">
                    <li data-stage-card x-data="{ failedUrl: null }"
                        :data-area="object.area === 'fauna' && sceneRecord(object)?.kind === 'Ryba' ? 'fish' : object.area"
                        :data-zone="fishZone(object.catalogId) ?? ''" :data-x="object.x" :data-z="object.z" :data-rotation="object.rotationDeg">
                        <span class="text-sm" x-show="['missing', 'failed'].includes(assetStates[object.instanceId])">Zas&oacute;b sceny &mdash; brak danych lub nie uda&#322;o si&#281; go pobra&#263;.</span>
                        <p x-show="object.area === 'flora' && !futurePreview">
                            Model w przygotowaniu
                            <span x-show="recordPlantHeight(sceneRecord(object)) !== null" x-text="' · Wysokość katalogowa: ' + sceneRecord(object)?.plantSize"></span>
                        </p>
                        <p x-show="assetStates[object.instanceId] === 'example'">Przykładowa bryła CC0</p>
                        <template x-if="object.area === 'decorations' && bundle?.assets?.[object.catalogId]?.glb">
                            <p class="text-sm">
                                <span x-show="!bundle.assets[object.catalogId].glb.scaleCm">Skala elementu &mdash; brak danych.</span>
                                <span x-show="bundle.assets[object.catalogId].glb.attributionRequired" x-text="[bundle.assets[object.catalogId].glb.author, bundle.assets[object.catalogId].glb.source, bundle.assets[object.catalogId].glb.licence].filter(Boolean).join(' / ')"></span>
                            </p>
                        </template>
                        <button type="button" class="creator-pill min-h-11" :aria-pressed="selectedId === object.instanceId"
                            @click="selectedId = object.instanceId; anchorStatus = ''; $nextTick(() => $refs.anchorEditor?.querySelector('input')?.focus())"
                            x-text="anchorLabel(object, index)"></button>
                        @if ($simulation)
                            <p x-show="object.area === 'fauna'" x-text="fishBehavior(object.catalogId)"></p>
                        @endif
                        <template x-if="scenePhoto(object.catalogId) && failedUrl !== scenePhoto(object.catalogId).url">
                            <div class="creator-card-media">
                                <img :src="scenePhoto(object.catalogId).url" alt="" loading="lazy" decoding="async" x-on:error="failedUrl = $el.getAttribute('src')">
                            </div>
                        </template>
                        @include('creator._scene-photo-credit', ['asset' => 'sceneAsset(object.catalogId)', 'kind' => 'sceneAssetKind(object.catalogId)', 'showCredit' => 'sceneAsset(object.catalogId)?.attributionRequired'])
                        <span x-show="!sceneAsset(object.catalogId)">Zdjęcie sceny — brak danych</span>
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
                    @include('creator._card-photo', ['sceneCard' => true])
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
                            <label class="grid min-w-0 gap-1" @if ($field === 'rotationDeg') x-show="selectedAnchor?.area !== 'fauna'" @endif>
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
    @if ($extendedStage)
        <section x-show="sceneTab === 'compare' && !admire" x-cloak class="creator-scene-panel" aria-label="Gotowość akwarium">
            <h2>Gotowość akwarium</h2>
            <details>
                <summary>Obsada · <span x-text="compatibility.assessed ? compatibilityVerdictLabel : 'brak danych'"></span></summary>
                <ul x-show="visibleFindings.length">
                    <template x-for="finding in visibleFindings" :key="finding.key">
                        <li>
                            <span x-text="finding.text"></span>
                            <details x-show="finding.evidence?.length">
                                <summary>Dlaczego?</summary>
                                <template x-for="(evidence, index) in finding.evidence" :key="index">
                                    <p x-text="evidence.text"></p>
                                </template>
                            </details>
                        </li>
                    </template>
                </ul>
                <button type="button" class="creator-pill" @click="goToStep(2)">Porównaj obsadę</button>
            </details>
            <details>
                <summary>Wyposażenie</summary>
                @foreach (['heating' => 'Ogrzewanie', 'co2' => 'CO₂'] as $key => $label)
                    <div>
                        <p>{{ $label }} · <span x-text="equipmentResult.hints.{{ $key }}.text ?? 'brak danych'"></span></p>
                        <details class="why" x-show="equipmentResult.hints.{{ $key }}.evidence.length">
                            <summary>Dlaczego?</summary>
                            <ul>
                                <template x-for="(evidence, index) in equipmentResult.hints.{{ $key }}.evidence" :key="index">
                                    <li>
                                        <span x-text="evidence.text"></span>
                                        <small x-show="evidence.batch !== null" x-text="'(partia bazy ' + evidence.batch + ')'"></small>
                                    </li>
                                </template>
                            </ul>
                        </details>
                    </div>
                @endforeach
                <button type="button" class="creator-pill" @click="goToStep(4)">Sprawdź wyposażenie</button>
            </details>
            <details>
                <summary>Dojrzewanie</summary>
                <p x-text="simulationValue(simulationResults.tank?.maturation)"></p>
                <template x-for="row in simulationRows.filter(row => row.feature === 'maturation')" :key="row.subject">
                    <p x-text="row.explanation"></p>
                </template>
            </details>
            <details>
                <summary>Obciążenie</summary>
                <p>Brak danych</p>
            </details>
        </section>
    @endif
    <details x-show="!admire" class="creator-material-sources">
        <summary>Źródła materiałów</summary>
        <ul>
            @foreach (json_decode(file_get_contents(public_path('creator-materials/manifest.json')), true, flags: JSON_THROW_ON_ERROR) as $material)
                <li><a href="{{ $material['source'] }}">{{ $material['name'] }}</a> · {{ implode(', ', $material['authors']) }} · {{ $material['licence'] }}</li>
            @endforeach
            <template x-for="source in sceneSources" :key="source.key">
                <li>
                    <span x-text="[source.name, source.author, source.source].filter(Boolean).join(' · ')"></span>
                    · <template x-if="source.licence === 'cc_by_4'">
                        <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>
                    </template>
                    <span x-text="{ cc0: 'CC0', own_photo: 'Zdjęcie własne', manufacturer_consent: 'Zgoda producenta' }[source.licence]"></span>
                    <span x-show="source.kind" x-text="' · ' + source.kind"></span>
                </li>
            </template>
        </ul>
        @if ($extendedStage)
            <p>Bryły CC0 przy dekoracjach katalogowych pokazują przykładowy kształt.</p>
        @endif
    </details>
</section>
