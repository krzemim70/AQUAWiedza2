<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end gap-4 rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
            <div>
                <label for="queue-area-filter" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                    Typ rekordu (obszar)
                </label>
                <select
                    id="queue-area-filter"
                    wire:model.live="area"
                    class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100"
                >
                    <option value="">Wszystkie obszary</option>
                    @foreach ($this->areaOptions as $areaValue => $areaLabel)
                        <option value="{{ $areaValue }}">{{ $areaLabel }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="queue-kind-filter" class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-200">
                    Zakres kolejki
                </label>
                <select
                    id="queue-kind-filter"
                    wire:model.live="kind"
                    class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100"
                >
                    <option value="all">Wszystko ({{ $this->counts['specs'] + $this->counts['photos'] }})</option>
                    <option value="specs">Specyfikacje w szkicu ({{ $this->counts['specs'] }})</option>
                    <option value="photos">Niezweryfikowane zdjęcia ({{ $this->counts['photos'] }})</option>
                </select>
            </div>
        </div>

        @if ($kind !== 'photos')
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <h2 class="mb-3 text-base font-semibold text-gray-900 dark:text-white">
                    Specyfikacje w stanie szkicu ({{ $this->counts['specs'] }})
                </h2>

                @if ($this->draftSpecs->isEmpty())
                    <p class="text-sm text-gray-600 dark:text-gray-400">Brak specyfikacji do weryfikacji dla wybranego filtra.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2">Obszar</th>
                                    <th class="px-3 py-2">ID</th>
                                    <th class="px-3 py-2">Rekord</th>
                                    <th class="px-3 py-2">Źródło</th>
                                    <th class="px-3 py-2">Cytat</th>
                                    <th class="px-3 py-2 text-right">Akcje</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($this->draftSpecs as $spec)
                                    <tr>
                                        <td class="px-3 py-2 whitespace-nowrap">{{ $spec->record->area->label() }}</td>
                                        <td class="px-3 py-2 whitespace-nowrap font-mono text-xs">{{ $spec->record->legacy_id }}</td>
                                        <td class="px-3 py-2">{{ $spec->record->activeEntry?->label() ?? $spec->record->legacy_id }}</td>
                                        <td class="px-3 py-2">{{ $spec->source_kind->label() }}</td>
                                        <td class="px-3 py-2 max-w-md">{{ \Illuminate\Support\Str::limit($spec->evidence_quote, 90) }}</td>
                                        <td class="px-3 py-2 whitespace-nowrap text-right">
                                            <div class="inline-flex items-center gap-2">
                                                <a
                                                    href="{{ $this->editSpecUrl($spec) }}"
                                                    class="rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                                                >
                                                    Edytuj
                                                </a>
                                                <button
                                                    type="button"
                                                    wire:click="verifySpec({{ $spec->id }})"
                                                    class="rounded-lg bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-700"
                                                >
                                                    Zweryfikuj
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif

        @if ($kind !== 'specs')
            <section class="rounded-xl border border-gray-200 bg-white p-4 dark:border-white/10 dark:bg-gray-900">
                <h2 class="mb-3 text-base font-semibold text-gray-900 dark:text-white">
                    Niezweryfikowane zdjęcia ({{ $this->counts['photos'] }})
                </h2>

                @if ($this->unverifiedPhotos->isEmpty())
                    <p class="text-sm text-gray-600 dark:text-gray-400">Brak zdjęć do weryfikacji dla wybranego filtra.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-white/10 dark:text-gray-400">
                                <tr>
                                    <th class="px-3 py-2">Miniatura</th>
                                    <th class="px-3 py-2">Obszar</th>
                                    <th class="px-3 py-2">ID</th>
                                    <th class="px-3 py-2">Rekord</th>
                                    <th class="px-3 py-2">Autor</th>
                                    <th class="px-3 py-2">Licencja</th>
                                    <th class="px-3 py-2 text-right">Akcje</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($this->unverifiedPhotos as $photo)
                                    @php($previewUrl = $photo->publicUrl())
                                    @php($entryUrl = $this->viewEntryUrl($photo))
                                    <tr>
                                        <td class="px-3 py-2">
                                            @if ($previewUrl)
                                                <img src="{{ $previewUrl }}" alt="Miniatura {{ $photo->record->legacy_id }}" class="h-12 w-16 rounded object-cover" loading="lazy" referrerpolicy="no-referrer">
                                            @else
                                                <span class="text-xs text-gray-400">brak</span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-2 whitespace-nowrap">{{ $photo->record->area->label() }}</td>
                                        <td class="px-3 py-2 whitespace-nowrap font-mono text-xs">{{ $photo->record->legacy_id }}</td>
                                        <td class="px-3 py-2">{{ $photo->record->activeEntry?->label() ?? $photo->record->legacy_id }}</td>
                                        <td class="px-3 py-2">{{ $photo->author ?: 'brak danych' }}</td>
                                        <td class="px-3 py-2">
                                            @if ($photo->hasLicence())
                                                {{ $photo->licence }}
                                            @else
                                                <span class="font-medium text-amber-700 dark:text-amber-400">brak danych (niepubliczne)</span>
                                            @endif
                                        </td>
                                        <td class="px-3 py-2 whitespace-nowrap text-right">
                                            <div class="inline-flex items-center gap-2">
                                                @if ($entryUrl)
                                                    <a
                                                        href="{{ $entryUrl }}"
                                                        class="rounded-lg border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                                                    >
                                                        Rekord
                                                    </a>
                                                @endif
                                                <button
                                                    type="button"
                                                    wire:click="verifyPhoto({{ $photo->id }})"
                                                    class="rounded-lg bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-700"
                                                >
                                                    Zweryfikuj
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        @endif
    </div>
</x-filament-panels::page>
