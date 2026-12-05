@extends('layouts.public')

@section('title', 'Kreator akwarium — Aikwarium')
@section('description', 'Kreator akwarium: dobierz litraż, ryby i bezkręgowce, rośliny, sprzęt oraz pielęgnację z porównaniem zgodności na podstawie bazy wiedzy Aikwarium.')
@section('image', '/creator-materials/kadr-startowy.jpg')
@section('main', 'creator-page')
@if (request()->query->has('plan') || request()->query->has('zestaw'))
    @section('noindex', 'true')
@endif

@push('head')
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta property="og:image:alt" content="Pusty szklany zbiornik z jasnym piaskiem">
    @if ($hasCatalog && $stage3d && $openingImage !== null)
        <link rel="preload" href="{{ asset(ltrim($openingImage, '/')) }}" as="image" fetchpriority="high">
    @elseif ($hasCatalog)
        <link rel="preload" href="{{ $bundleUrl }}" as="fetch" crossorigin>
    @endif
    @livewireStyles
@endpush

@section('content')
    <header class="creator-header {{ $extendedStage ? 'creator-header-scene' : '' }}">
        <div class="creator-header-copy">
            @if ($extendedStage)
                <h1>Kreator akwarium</h1>
            @else
                <p class="eyebrow">Kreator akwarium</p>
                <h1>Zaplanuj swoje akwarium</h1>
                <p class="lead">Ułóż zestaw w sześciu krokach na podstawie danych katalogu Aikwarium. Szkic zapisuje się automatycznie w przeglądarce.</p>
            @endif
        </div>

    </header>

    @if (! $hasCatalog)
        <section class="empty-state" role="status" aria-live="polite">
            <x-heroicon-o-sparkles aria-hidden="true" />
            <h2>Katalog w przygotowaniu</h2>
            <p>Aktywna partia bazy wiedzy nie została jeszcze opublikowana. Wróć wkrótce, aby ułożyć obsadę i wyposażenie zbiornika.</p>
        </section>
    @else
        <div class="creator-layout" x-data='aquariumCreator(@json($config, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP))'
            @if ($simulation) x-effect="updateSimulation()" @endif>
            <p class="creator-notice mb-4" x-show="layoutUnsupported" x-cloak role="status">Układ sceny ma nieobsługiwaną wersję. Zapis planu jest zablokowany.</p>
            <p class="creator-notice mb-4" x-show="draftConflict" x-cloak role="status">Szkic z tej przeglądarki pochodzi z innej wersji planu. Wczytano wersję zapisaną na koncie.</p>
            <p class="creator-notice mb-4" x-show="draftStorageConflict" x-cloak role="status">Szkic zmienił się w innej karcie. Odśwież tę stronę, aby wczytać aktualną wersję.</p>
            <div class="creator-notice mb-4" x-show="incomingSet" x-cloak role="region" aria-label="Udostępniony zestaw">
                <p role="status">Zastąpić swój szkic udostępnionym zestawem?</p>
                <button type="button" class="creator-pill min-h-11" @click="acceptSharedSet()">Zastąp szkic</button>
                <button type="button" class="creator-pill min-h-11" @click="dismissSharedSet()">Zachowaj swój szkic</button>
            </div>
            <div class="mb-4 flex flex-wrap items-center gap-2" x-show="!loading && !loadError" x-cloak>
                <button type="button" class="creator-pill min-h-11" x-ref="shareButton" @click="shareSet()" :disabled="layoutUnsupported">Udostępnij zestaw</button>
                <label x-show="sharedUrl" class="min-w-0 max-w-full">
                    <span class="sr-only">Link do zestawu</span>
                    <input class="creator-pill min-h-11 max-w-full" type="url" readonly :value="sharedUrl" @focus="$el.select()">
                </label>
                <p role="status" x-text="shareStatus"></p>
            </div>
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3" x-show="draftStatusNote" x-cloak>
                <div role="status" aria-live="polite" class="min-w-0 flex-1">
                    <template x-if="draftStatusNote">
                        <div class="creator-notice flex flex-wrap items-center justify-between gap-3">
                            <p class="m-0 text-sm" x-text="draftStatusNote"></p>
                            <div class="flex flex-wrap gap-2">
                                <template x-if="withdrawnItems.length > 0">
                                    <button type="button" class="creator-pill" @click="removeWithdrawnItems()">Usuń wycofane pozycje</button>
                                </template>
                                <button type="button" class="creator-pill" @click="draftStatusNote = null">Ukryj</button>
                            </div>
                        </div>
                    </template>
                </div>

            </div>

            <noscript>
                <div class="creator-notice creator-notice-warn" role="status">
                    <p>Kreator działa interaktywnie w przeglądarce i wymaga włączonego JavaScriptu. Możesz też skorzystać z <a href="{{ route('drop.show') }}">Szybkiego doboru ryb</a>.</p>
                </div>
            </noscript>

            <div x-show="loading" class="creator-notice" role="status" aria-live="polite">
                <p>Ładowanie katalogu gatunków, roślin, sprzętu, dekoracji i pielęgnacji…</p>
                <p id="creator-browser-support" hidden>Ta przeglądarka nie obsługuje kreatora. Otwórz go w aktualnej przeglądarce.</p>
            </div>

            <div x-show="loadError" x-cloak class="creator-notice creator-notice-warn" role="alert">
                <p>Nie udało się pobrać pakietu katalogu. Sprawdź połączenie i spróbuj ponownie.</p>
                <button type="button" class="creator-add-btn mt-2" @click="loadBundle()">Spróbuj ponownie</button>
            </div>

            @if ($stage3d)
                @include('creator._stage3d')
            @endif

            @include('creator._stepper')
            <template x-if="clearConfirmOpen">
                <div class="flex flex-wrap items-center gap-2 rounded-full border border-line bg-white px-3 py-1" role="region" aria-label="Potwierdzenie czyszczenia szkicu">
                    <span class="text-sm font-semibold text-ink">Wyczyścić szkic?</span>
                    <button type="button" class="creator-add-btn" @click="clearDraft()">Tak, wyczyść</button>
                    <button type="button" class="creator-pill" @click="clearConfirmOpen = false">Anuluj</button>
                </div>
            </template>

            <div class="creator-workspace">
                <div class="creator-main-col">
                    @include('creator._step-tank')
                    @include('creator._step-fauna')
                    @include('creator._step-flora')
                    @include('creator._step-equipment')
                    @include('creator._step-care')
                    @include('creator._step-shopping')
                </div>

                @include('creator._live-preview')
            </div>
        </div>
        <template id="creator-scripts">
            @vite(['resources/js/creator.js'])
            @livewireScripts
        </template>
        <script>
            (function () {
                var message = document.getElementById('creator-browser-support');
                if (!message) return;
                function unsupported() {
                    if (message.previousElementSibling) message.previousElementSibling.hidden = true;
                    message.hidden = false;
                }
                if (!('noModule' in document.createElement('script'))) {
                    unsupported();
                    return;
                }
                var layout = message.closest ? message.closest('.creator-layout') : null;
                var template = document.getElementById('creator-scripts');
                var scripts = template && template.content ? template.content.querySelectorAll('script') : [];
                function verify() {
                    if (!layout || !layout.hasAttribute('data-creator-started')) unsupported();
                }
                function finish() {
                    if (document.readyState === 'loading') {
                        document.addEventListener('DOMContentLoaded', verify, { once: true });
                        return;
                    }
                    if (window.Livewire && typeof window.Livewire.start === 'function' && layout && !layout.hasAttribute('data-creator-started')) {
                        try {
                            window.Livewire.start();
                        } catch (e) {
                            unsupported();
                            return;
                        }
                    }
                    verify();
                }
                var hadModule = false;
                function start(index) {
                    if (index === scripts.length) {
                        if (hadModule && !window.__creatorModuleLoaded) {
                            unsupported();
                            return;
                        }
                        finish();
                        return;
                    }
                    var source = scripts[index];
                    if (source.type !== 'module' && hadModule && !window.__creatorModuleLoaded) {
                        unsupported();
                        return;
                    }
                    if (source.type === 'module') hadModule = true;
                    var script = document.createElement('script');
                    var attributes = source.attributes;
                    for (var i = 0; i < attributes.length; i++) {
                        script.setAttribute(attributes[i].name, attributes[i].value);
                    }
                    if (!source.hasAttribute('src')) {
                        script.textContent = source.textContent;
                        document.head.appendChild(script);
                        start(index + 1);
                        return;
                    }
                    script.onload = function () { start(index + 1); };
                    script.onerror = unsupported;
                    document.head.appendChild(script);
                }
                var opening = document.getElementById('creator-opening');
                function afterOpening() {
                    if (document.hidden) {
                        start(0);
                        return;
                    }
                    requestAnimationFrame(function () {
                        requestAnimationFrame(function () { start(0); });
                    });
                }
                if (!opening) start(0);
                else if (opening.complete) afterOpening();
                else {
                    opening.addEventListener('load', afterOpening, { once: true });
                    opening.addEventListener('error', afterOpening, { once: true });
                }
            })();
        </script>
    @endif
@endsection
