<aside class="creator-preview-desktop" aria-label="Podgląd zbiornika na żywo">
    <div class="creator-preview-card">
        <div class="creator-preview-head">
            <h2 class="text-lg font-semibold">Podgląd zbiornika</h2>
            <span class="creator-preview-badge tabular-nums" x-text="displayVolumeText"></span>
        </div>

        <section class="creator-tank-summary" aria-label="Schemat wybranego zbiornika i stref">
            <p class="font-semibold" x-show="items.length === 0">Pusty zbiornik z piaskiem</p>
            <dl x-show="selectedZones.length > 0">
                <template x-for="[zone, count] in selectedZones" :key="zone">
                    <div class="flex justify-between gap-2">
                        <dt x-text="'Strefa: ' + zone"></dt>
                        <dd class="tabular-nums" x-text="count + ' szt.'"></dd>
                    </div>
                </template>
            </dl>
            <p class="creator-substrate">Podłoże początkowe · Piasek</p>
        </section>

        <div class="creator-preview-status" role="status" aria-live="polite">
            <p class="m-0 font-semibold">
                <strong class="tabular-nums" x-text="totalSelectedSpecies"></strong>
                <span x-text="totalSelectedSpecies === 1 ? 'pozycja' : (totalSelectedSpecies % 10 >= 2 && totalSelectedSpecies % 10 <= 4 && (totalSelectedSpecies % 100 < 12 || totalSelectedSpecies % 100 > 14) ? 'pozycje' : 'pozycji')"></span>
                (<span class="tabular-nums" x-text="totalSelectedUnits"></span> szt.)
            </p>
            <p class="mt-1 mb-0 text-xs text-dark-muted" x-text="compatibilityVerdictLabel"></p>
            <p class="mt-1 mb-0 text-xs text-dark-muted tabular-nums">
                Fauna: <span x-text="selectedCountForArea('fauna')"></span> ·
                Flora: <span x-text="selectedCountForArea('flora')"></span> ·
                Sprzęt: <span x-text="selectedCountForArea('equipment')"></span> ·
                Dekoracje: <span x-text="selectedCountForArea('decorations')"></span> ·
                Pielęgnacja: <span x-text="selectedCountForArea('care')"></span>
            </p>
        </div>

        <p x-show="futurePreview && items.length" x-cloak>Usunięcie pozycji przełączy okres na „Dziś”.</p>
        <template x-if="items.length > 0">
            <ul class="creator-preview-list" aria-label="Wybrane pozycje w podglądzie">
                <template x-for="item in flatSelectedItems" :key="'preview-item-' + item.area + ':' + item.id">
                    <li class="creator-preview-row">
                        <div class="min-w-0 flex-1">
                            <div class="creator-preview-row-name font-semibold" x-text="item.name"></div>
                            <div class="creator-preview-row-muted tabular-nums" x-text="item.groupLabel + ' · ' + item.qty + ' szt.'"></div>
                        </div>
                        <button
                            type="button"
                            class="creator-preview-remove"
                            :aria-label="'Usuń z zestawu: ' + item.name"
                            @click="setQty(item.area, item.id, 0)"
                        >
                            <x-heroicon-o-x-mark class="icon" aria-hidden="true" />
                        </button>
                    </li>
                </template>
            </ul>
        </template>

        <div class="mt-4 flex flex-wrap gap-2" x-show="step !== 6">
            <button type="button" class="button button-light w-full" @click="goToStep(6)">
                Przejdź do podsumowania
            </button>
        </div>
    </div>
</aside>

{{-- Dolny pasek mobilny (< 1024 px) --}}
<div class="creator-mobile-bar" role="region" aria-label="Podręczne podsumowanie kreatora">
    <div class="min-w-0">
        <div class="text-sm font-semibold text-white tabular-nums" x-text="displayVolumeText"></div>
        <div class="text-xs text-dark-muted tabular-nums" x-text="totalSelectedSpecies + ' poz. · ' + totalSelectedUnits + ' szt.'"></div>
    </div>
    <button type="button" class="button button-light" @click="openMobileDialog()">
        Podgląd zestawu
    </button>
</div>

{{-- Szuflada mobilna (<dialog>) z pełnym podsumowaniem i obsługą Escape --}}
<dialog
    x-ref="previewDialog"
    class="creator-dialog"
    aria-labelledby="creator-dialog-title"
    @click="if ($event.target === $el) closeMobileDialog()"
>
    <div class="creator-dialog-body">
        <div class="creator-preview-head">
            <h2 id="creator-dialog-title" class="text-lg font-semibold text-white">Podgląd zestawu</h2>
            <button
                type="button"
                class="creator-dialog-close"
                aria-label="Zamknij podgląd zestawu"
                @click="closeMobileDialog()"
            >
                <x-heroicon-o-x-mark class="icon" aria-hidden="true" />
            </button>
        </div>

        <p class="mt-0 mb-3 text-sm text-dark-muted tabular-nums" x-text="displayVolumeText + ' · ' + tank.type"></p>

        <div class="creator-preview-status">
            <p class="m-0 font-semibold">
                <strong class="tabular-nums" x-text="totalSelectedSpecies"></strong>
                <span x-text="totalSelectedSpecies === 1 ? 'pozycja' : (totalSelectedSpecies % 10 >= 2 && totalSelectedSpecies % 10 <= 4 && (totalSelectedSpecies % 100 < 12 || totalSelectedSpecies % 100 > 14) ? 'pozycje' : 'pozycji')"></span>
                (<span class="tabular-nums" x-text="totalSelectedUnits"></span> szt.)
            </p>
            <p class="mt-1 mb-0 text-xs text-dark-muted" x-text="compatibilityVerdictLabel"></p>
        </div>

        <template x-if="items.length === 0">
            <p class="text-sm text-dark-muted">Pusty zbiornik z piaskiem.</p>
        </template>

        <p x-show="futurePreview && items.length" x-cloak>Usunięcie pozycji przełączy okres na „Dziś”.</p>
        <template x-if="items.length > 0">
            <ul class="creator-preview-list">
                <template x-for="item in flatSelectedItems" :key="'dlg-item-' + item.area + ':' + item.id">
                    <li class="creator-preview-row">
                        <div class="min-w-0 flex-1">
                            <div class="creator-preview-row-name font-semibold" x-text="item.name"></div>
                            <div class="creator-preview-row-muted tabular-nums" x-text="item.groupLabel + ' · ' + item.qty + ' szt.'"></div>
                        </div>
                        <button
                            type="button"
                            class="creator-preview-remove"
                            :aria-label="'Usuń z zestawu: ' + item.name"
                            @click="setQty(item.area, item.id, 0)"
                        >
                            <x-heroicon-o-x-mark class="icon" aria-hidden="true" />
                        </button>
                    </li>
                </template>
            </ul>
        </template>

        <div class="mt-4 flex flex-wrap gap-2">
            <button type="button" class="button button-light w-full" @click="closeMobileDialog(); goToStep(6)">
                Przejdź do podsumowania
            </button>
        </div>
    </div>
</dialog>
