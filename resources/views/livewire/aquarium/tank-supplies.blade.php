@php
    $addErrors = $errors->getBag('supply');
    $formatAmount = static fn (float $value): string => rtrim(rtrim(number_format($value, 2, ',', "\u{00A0}"), '0'), ',');
@endphp
<div class="[&_a]:scroll-mt-24 [&_button]:scroll-mt-24 [&_input]:scroll-mt-24 [&_select]:scroll-mt-24">
    <div aria-live="polite" aria-atomic="true">
        @if (session('supply_status'))
            <x-alert type="success">{{ session('supply_status') }}</x-alert>
        @endif
        @if (session('notification_consent_status'))
            <x-alert type="success" class="mt-3">{{ session('notification_consent_status') }}</x-alert>
        @endif
    </div>

    @if (session('ask_notification_consent') === 'low_stock')
        <div class="my-4">
            <x-notification-consent-card topic="low_stock" />
        </div>
    @endif

    <p class="text-sm text-muted tabular-nums">
        Stan i liczba dni to szacunek na podstawie wpisanych przez Ciebie dawek, harmonogramu i zdarzeń.
        @if ($limit === null)
            Aktywne pozycje w zbiorniku: {{ count($items) }} (bez limitu w planie Pro).
        @else
            Limit aktywnych pozycji na tym koncie: {{ count($items) }} / {{ $limit }}.
        @endif
    </p>

    @if (($proposals ?? collect())->isNotEmpty())
        <section aria-labelledby="restock-proposals-heading" class="my-6 rounded-lg border border-line bg-tint p-4 space-y-4">
            <div>
                <h3 id="restock-proposals-heading" class="!mb-1">Propozycje uzupełnienia z odebranych zamówień</h3>
                <p class="!mb-0 text-sm text-muted">
                    Uzupełnij brakujące dane lub wybierz zbiornik, aby dodać kupione opakowanie do historii zapasów.
                </p>
            </div>

            <ul class="m-0 list-none space-y-4 p-0">
                @foreach ($proposals as $proposal)
                    @php
                        $proposalErrors = $errors->getBag('proposal-'.$proposal->id);
                        $proposalPurchasedLabel = $proposal->purchased_at
                            ->timezone((string) config('app.display_timezone', 'Europe/Warsaw'))
                            ->format('d.m.Y');
                        $selectedTankId = old('tank_id', $proposal->tank_id ?? (count($ownTanks) === 1 ? array_key_first($ownTanks) : ''));
                        $selectedUnit = old('unit', $proposal->unit?->value ?? '');
                        $selectedPackageAmount = old('package_amount', $proposal->package_amount !== null ? (string) ((float) $proposal->package_amount) : '');
                    @endphp
                    <li id="proposal-{{ $proposal->id }}" class="scroll-mt-24 rounded-md border border-line bg-white p-4 space-y-3">
                        <div class="space-y-1">
                            <h4 class="!mb-0 font-semibold">{{ $proposal->product_name }}</h4>
                            <p class="!mb-0 text-sm text-muted">
                                Sklep: {{ $proposal->shop_name }} · Odebrano: {{ $proposalPurchasedLabel }} · Kupiona liczba opakowań: {{ $proposal->purchased_qty }}
                                @if ($proposal->variant !== '')
                                    · Wariant: {{ $proposal->variant }}
                                @endif
                            </p>
                            <p class="!mb-0 text-sm">
                                Produkt w katalogu: <strong>{{ $proposal->catalog_id ?? 'brak danych' }}</strong> ·
                                Jednostka: <strong>{{ $proposal->unit?->label() ?? 'brak danych' }}</strong> ·
                                Wielkość opakowania: <strong>{{ $proposal->package_amount !== null ? $formatAmount((float) $proposal->package_amount) : 'brak danych' }}</strong> ·
                                Zbiornik: <strong>{{ $proposal->tank_id !== null ? ($ownTanks[$proposal->tank_id] ?? 'brak danych') : 'brak danych' }}</strong>
                            </p>
                            @if (in_array('unit_mismatch', $proposal->missing_fields ?? [], true))
                                <p class="!mb-0 text-sm text-danger">Jednostka z oferty różni się od jednostki istniejącego zapasu. Sprawdź i wybierz właściwą jednostkę.</p>
                            @endif
                            @if (in_array('supply_limit', $proposal->missing_fields ?? [], true))
                                <p class="!mb-0 text-sm text-danger">Osiągnięto limit aktywnych zapasów w zbiorniku. Zarchiwizuj starszą pozycję albo włącz plan Pro przed potwierdzeniem.</p>
                            @endif
                        </div>

                        @if ($proposalErrors->any())
                            <x-alert type="error" role="alert">{{ $proposalErrors->first() }}</x-alert>
                        @endif

                        <form method="POST" action="{{ route('aquarium.supplies.proposals.confirm', $proposal->id) }}" class="space-y-3">
                            @csrf
                            <input type="hidden" name="return_tank" value="{{ $tankId }}">
                            @if ($proposal->catalog_id !== null)
                                <input type="hidden" name="catalog_id" value="{{ $proposal->catalog_id }}">
                            @endif

                            <div class="grid gap-3 sm:grid-cols-3">
                                <label for="proposal-tank-{{ $proposal->id }}" class="!m-0">
                                    Zbiornik
                                    <select id="proposal-tank-{{ $proposal->id }}" name="tank_id" class="min-h-11" required>
                                        <option value="">Wybierz zbiornik</option>
                                        @foreach ($ownTanks as $ownTankId => $ownTankName)
                                            <option value="{{ $ownTankId }}" @selected((string) $selectedTankId === (string) $ownTankId)>{{ $ownTankName }}</option>
                                        @endforeach
                                    </select>
                                </label>

                                <label for="proposal-unit-{{ $proposal->id }}" class="!m-0">
                                    Jednostka
                                    <select id="proposal-unit-{{ $proposal->id }}" name="unit" class="min-h-11" required>
                                        <option value="">Wybierz jednostkę</option>
                                        @foreach ($units as $unit)
                                            <option value="{{ $unit->value }}" @selected((string) $selectedUnit === $unit->value)>{{ $unit->label() }}</option>
                                        @endforeach
                                    </select>
                                </label>

                                <label for="proposal-amount-{{ $proposal->id }}" class="!m-0">
                                    Wielkość 1 opakowania
                                    <input id="proposal-amount-{{ $proposal->id }}" type="number" name="package_amount" step="0.01" min="0.01" max="999999" required
                                        class="min-h-11" value="{{ is_scalar($selectedPackageAmount) ? $selectedPackageAmount : '' }}" placeholder="brak danych">
                                </label>
                            </div>

                            <div class="flex flex-wrap items-center gap-3">
                                <x-button type="submit">Potwierdź uzupełnienie</x-button>
                            </div>
                        </form>

                        <form method="POST" action="{{ route('aquarium.supplies.proposals.dismiss', $proposal->id) }}" class="!m-0">
                            @csrf
                            <input type="hidden" name="return_tank" value="{{ $tankId }}">
                            <x-button type="submit" variant="ghost">Odrzuć propozycję</x-button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($items === [])
        <x-empty-state>
            <h3>Brak zapisanych zapasów</h3>
            <p>Dodaj preparat lub karmę z katalogu poniżej, aby śledzić stan opakowania.</p>
            @unless ($atLimit)
                <x-button variant="secondary" href="#supply-search">Wyszukaj preparat lub karmę</x-button>
            @endunless
        </x-empty-state>
    @else
        <ul class="m-0 list-none divide-y divide-line border-t border-line p-0">
            @foreach ($items as $item)
                @php
                    $row = $item['row'];
                    $name = $item['name'];
                    $projection = $item['projection'];
                    $reorderOffer = $item['reorderOffer'];
                    $lastPurchase = $item['lastPurchase'] ?? null;
                    $lastPurchaseOffer = $item['lastPurchaseOffer'] ?? null;
                    $preferredMissing = $item['preferredMissing'];
                    $unitLabel = $row->unit->label();
                    $rowErrors = $errors->getBag('supply-'.$row->id);
                    $displayName = $name ?? $row->catalog_id;
                    $useKey = (string) \Illuminate\Support\Str::uuid();
                    $restockKey = (string) \Illuminate\Support\Str::uuid();
                    $rowReadOnly = $item['readOnly'];
                    $rowReadOnlyMessage = $item['readOnlyMessage'];
                @endphp
                <li id="supply-{{ $row->id }}" class="scroll-mt-24">
                    <div class="space-y-4 py-4">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div class="min-w-0 space-y-1">
                                <h3 class="!mb-0 wrap-break-word">
                                    @if ($name !== null)
                                        <a class="inline-flex min-h-11 items-center" href="{{ route('catalog.show', ['care', $row->catalog_id]) }}">{{ $name }}</a>
                                    @else
                                        {{ $row->catalog_id }}
                                    @endif
                                    @if ($rowReadOnly)
                                        <span class="ml-2 inline-block rounded border border-line bg-tint px-2 py-0.5 text-xs font-medium text-muted">Tylko do odczytu</span>
                                    @endif
                                </h3>
                                <p class="!mb-0 text-sm text-muted">
                                    {{ $name === null ? 'Brak rekordu w katalogu' : $row->catalog_id }}
                                </p>
                                <p class="!mb-0">
                                    Pozostało: <strong class="font-semibold tabular-nums">{{ $formatAmount($projection->remainingAmount) }}&nbsp;{{ $unitLabel }}</strong>
                                    <span class="text-muted">(opakowanie {{ $formatAmount((float) $row->package_amount) }}&nbsp;{{ $unitLabel }})</span>
                                </p>
                                <p class="!mb-0 text-sm text-muted">
                                    @if ($row->dose_amount === null)
                                        Dawkowanie: brak danych dawkowania producenta w bazie
                                    @elseif ($row->dose_per_liters !== null)
                                        Dawka z etykiety: {{ $formatAmount((float) $row->dose_amount) }}&nbsp;{{ $unitLabel }} na {{ $formatAmount((float) $row->dose_per_liters) }}&nbsp;l
                                        @if ($projection->dosePerUse !== null)
                                            (dla {{ $tank->volume_liters }}&nbsp;l: {{ $formatAmount($projection->dosePerUse) }}&nbsp;{{ $unitLabel }})
                                        @endif
                                    @else
                                        Stała porcja: {{ $formatAmount((float) $row->dose_amount) }}&nbsp;{{ $unitLabel }}
                                    @endif
                                    ·
                                    @if ($row->interval_days !== null)
                                        Harmonogram: co {{ $row->interval_days }} {{ $row->interval_days === 1 ? 'dzień' : 'dni' }}
                                    @elseif ($row->manual_reminder_on !== null)
                                        Twoje przypomnienie: {{ $row->manual_reminder_on->format('Y-m-d') }}
                                    @else
                                        Odejmowanie tylko po „Zastosowałem”
                                    @endif
                                </p>
                                @if ($row->preferred_shop_id !== null)
                                    <p class="!mb-0 text-sm text-muted">
                                        Preferowany sklep: {{ $shopNames[$row->preferred_shop_id] ?? 'sklep nr '.$row->preferred_shop_id }}
                                    </p>
                                @endif
                                @if ($lastPurchase !== null)
                                    @php
                                        $lastPurchasedDate = $lastPurchase->purchasedAt
                                            ->setTimezone((string) config('app.display_timezone', 'Europe/Warsaw'))
                                            ->format('d.m.Y');
                                        $oldPriceFmt = number_format($lastPurchase->priceGrosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
                                    @endphp
                                    <p class="!mb-0 text-sm text-muted">
                                        Ostatnio kupione: {{ $lastPurchase->shopName }} ({{ $lastPurchasedDate }})
                                        @if ($lastPurchaseOffer !== null)
                                            @if ($lastPurchaseOffer->priceGrosze !== $lastPurchase->priceGrosze)
                                                · zmiana ceny (poprzednio {{ $oldPriceFmt }}, obecnie {{ number_format($lastPurchaseOffer->priceGrosze / 100, 2, ',', "\u{00A0}") }}&nbsp;zł)
                                            @endif
                                        @else
                                            · poprzednia oferta jest obecnie niedostępna
                                        @endif
                                    </p>
                                @endif
                            </div>

                            <div class="text-sm">
                                @if ($projection->missingDataReason !== null)
                                    <p class="!mb-1 flex items-start gap-1 font-semibold text-danger" role="status">
                                        <x-heroicon-o-exclamation-triangle class="size-4 shrink-0" aria-hidden="true" />
                                        <span>Uwaga: {{ $projection->missingDataReason }}</span>
                                    </p>
                                    <a href="{{ route('calculators.volume') }}" class="inline-flex min-h-11 items-center">Uzupełnij litraż zbiornika</a>
                                @elseif ($projection->daysRemaining !== null)
                                    <p class="!mb-0 font-semibold tabular-nums">
                                        @if ($projection->daysRemaining === 1)
                                            został około 1 dzień
                                        @else
                                            zostało około {{ $projection->daysRemaining }} dni
                                        @endif
                                    </p>
                                    <p class="!mb-0 text-xs text-muted">Szacunek z harmonogramu użytkownika</p>
                                @else
                                    <p class="!mb-0 text-muted">Stan bez harmonogramu (bez prognozy dni).</p>
                                @endif
                            </div>
                        </div>

                        @if ($rowErrors->any())
                            <x-alert type="error" role="alert">{{ $rowErrors->first() }}</x-alert>
                        @endif

                        @if ($rowReadOnly && $rowReadOnlyMessage !== '')
                            <p class="!mb-0 text-sm text-muted">{{ $rowReadOnlyMessage }}</p>
                        @endif

                        <div class="flex flex-wrap items-center gap-3">
                            @unless ($rowReadOnly)
                                <form method="POST" action="{{ route('aquarium.supplies.event', [$tankId, $row->id]) }}" class="!m-0">
                                    @csrf
                                    <input type="hidden" name="kind" value="use">
                                    <input type="hidden" name="idempotency_key" value="{{ $useKey }}">
                                    <x-button type="submit" variant="secondary" :aria-label="'Zastosowałem: '.$displayName">Zastosowałem</x-button>
                                </form>

                                <form method="POST" action="{{ route('aquarium.supplies.event', [$tankId, $row->id]) }}" class="!m-0">
                                    @csrf
                                    <input type="hidden" name="kind" value="restock">
                                    <input type="hidden" name="idempotency_key" value="{{ $restockKey }}">
                                    <x-button type="submit" variant="secondary" :aria-label="'Otwórz nowe opakowanie: '.$displayName">Otwórz nowe opakowanie</x-button>
                                </form>
                            @endunless

                            @if ($reorderOffer !== null && $canCart)
                                <form method="POST" action="{{ route('cart.add') }}" class="!m-0 flex flex-wrap items-center gap-2">
                                    @csrf
                                    <input type="hidden" name="offer_id" value="{{ $reorderOffer->id }}">
                                    <input type="hidden" name="qty" value="1">
                                    <x-button type="submit" variant="secondary" :aria-label="'Zamów ponownie: '.$displayName.', '.$reorderOffer->shopName">
                                        Zamów ponownie ({{ $reorderOffer->shopName }})
                                    </x-button>
                                    <span class="text-sm text-muted">
                                        <x-offer-price :offer="$reorderOffer" :strong="false" />
                                        @if ($preferredMissing)
                                            · preferowany sklep nie ma teraz oferty, propozycja z okolicy
                                        @endif
                                    </span>
                                </form>
                            @else
                                <span class="text-sm text-muted">
                                    @if ($preferredMissing)
                                        Preferowany sklep nie ma teraz oferty.
                                    @endif
                                    Brak dostępnych ofert{{ $hasCity ? ' w okolicy' : '' }}.
                                    <a href="{{ route('catalog.show', ['care', $row->catalog_id]) }}" class="inline-flex min-h-11 items-center">Zobacz w katalogu</a>
                                </span>
                            @endif

                            <form method="POST" action="{{ route('aquarium.supplies.archive', [$tankId, $row->id]) }}" class="!m-0">
                                @csrf
                                <x-button type="submit" variant="ghost" :aria-label="'Archiwizuj zapas: '.$displayName">Archiwizuj zapas</x-button>
                            </form>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif

    <div id="supply-search" class="mt-8 scroll-mt-24 border-t border-line pt-6">
        <h3>Dodaj preparat lub karmę</h3>
        @if ($tankReadOnly)
            <x-alert type="info" role="status">{{ $tankReadOnlyMessage }}</x-alert>
        @elseif ($atLimit)
            <x-alert type="info" role="status">
                <p class="!mt-0">Osiągnięto limit aktywnych zapasów w tym zbiorniku ({{ $limit }}). Plan Pro daje zapasy bez limitu dla wszystkich zbiorników. Możesz też zarchiwizować zużytą pozycję, aby dodać nową.</p>
                @if ($proTrial->canStart)
                    <form method="POST" action="{{ route('account.pro-trial.start') }}" class="mt-3 !mb-0">
                        @csrf
                        <x-button type="submit" class="min-h-11">
                            Wypróbuj Pro przez {{ $proTrial->trialDays }} dni bez karty
                        </x-button>
                    </form>
                @endif
            </x-alert>
        @else
            <form method="GET" action="{{ route('aquarium.tank', $tankId) }}#supply-search" role="search" aria-label="Katalog pielęgnacji" class="flex flex-wrap items-end gap-3 !mt-0">
                <input type="hidden" name="karta" value="zapasy">
                <label for="supply-phrase" class="!m-0 min-w-0 flex-1 basis-48">
                    Nazwa lub ID z obszaru pielęgnacji
                    <input id="supply-phrase" type="search" name="szukaj" value="{{ $phrase }}" maxlength="100" class="min-h-11" required>
                </label>
                <x-button type="submit" variant="secondary">
                    <x-heroicon-o-magnifying-glass class="icon" aria-hidden="true" /> Szukaj preparatu
                </x-button>
            </form>

            @if ($addErrors->any())
                <x-alert type="error" role="alert">{{ $addErrors->first() }}</x-alert>
            @endif

            <div aria-live="polite">
                @if ($phrase !== '' && $results === [])
                    <p>Brak wyników.</p>
                @endif
            </div>

            @if ($results !== [])
                <form method="POST" action="{{ route('aquarium.supplies.store', ['szukaj' => $phrase]) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="tank" value="{{ $tankId }}">

                    <fieldset @if ($addErrors->has('catalog_id')) aria-describedby="supply-choice-error" @endif>
                        <legend>Wyniki wyszukiwania (pielęgnacja)</legend>
                        <div class="mb-4 space-y-2">
                            @foreach ($results as $entry)
                                <label class="!m-0 flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-line px-3 py-2">
                                    <input type="radio" name="catalog_id" value="{{ $entry->id }}" class="shrink-0" required
                                        @checked(old('catalog_id') === $entry->id)
                                        @if ($addErrors->has('catalog_id')) aria-invalid="true" @endif>
                                    <span class="min-w-0 wrap-break-word">
                                        {{ $entry->name }}
                                        @if (($entry->fields['producent'] ?? '') !== '')
                                            ({{ $entry->fields['producent'] }})
                                        @endif
                                        <span class="text-muted">· {{ $entry->id }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('catalog_id', 'supply')
                            <span id="supply-choice-error" role="alert" class="field-error">{{ $message }}</span>
                        @enderror
                    </fieldset>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <label for="supply-unit" class="!m-0">
                            Jednostka
                            <select id="supply-unit" name="unit" class="min-h-11" required>
                                @foreach ($units as $unit)
                                    <option value="{{ $unit->value }}" @selected(old('unit', 'ml') === $unit->value)>{{ $unit->label() }}</option>
                                @endforeach
                            </select>
                        </label>

                        <label for="supply-package" class="!m-0">
                            Pojemność / wielkość opakowania
                            <input id="supply-package" type="number" name="package_amount" step="0.01" min="0.01" max="999999" required
                                class="min-h-11" value="{{ is_scalar(old('package_amount')) ? old('package_amount') : '' }}">
                        </label>

                        <label for="supply-remaining" class="!m-0">
                            Pozostała ilość na start (opcjonalnie)
                            <input id="supply-remaining" type="number" name="remaining_amount" step="0.01" min="0" max="999999"
                                class="min-h-11" value="{{ is_scalar(old('remaining_amount')) ? old('remaining_amount') : '' }}"
                                placeholder="domyślnie pełne opakowanie">
                        </label>

                        <label for="supply-dose" class="!m-0">
                            Dawka z etykiety / stała porcja
                            <input id="supply-dose" type="number" name="dose_amount" step="0.01" min="0.01" max="999999" required
                                class="min-h-11" value="{{ is_scalar(old('dose_amount')) ? old('dose_amount') : '' }}">
                        </label>

                        <label for="supply-per-liters" class="!m-0">
                            Na ile litrów (puste = stała porcja, np. karma)
                            <input id="supply-per-liters" type="number" name="dose_per_liters" step="0.01" min="0.01" max="999999"
                                class="min-h-11" value="{{ is_scalar(old('dose_per_liters')) ? old('dose_per_liters') : '' }}">
                        </label>

                        <label for="supply-interval" class="!m-0">
                            Co ile dni (puste = tylko po „Zastosowałem”)
                            <input id="supply-interval" type="number" name="interval_days" step="1" min="1" max="3650"
                                class="min-h-11" value="{{ is_scalar(old('interval_days')) ? old('interval_days') : '' }}">
                        </label>

                        <label for="supply-shop" class="!m-0 sm:col-span-2">
                            Preferowany sklep do ponownego zamówienia (opcjonalnie)
                            <select id="supply-shop" name="preferred_shop_id" class="min-h-11">
                                <option value="">Oferty z okolicy</option>
                                @foreach ($shopNames as $shopId => $shopName)
                                    <option value="{{ $shopId }}" @selected((string) old('preferred_shop_id') === (string) $shopId)>{{ $shopName }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>

                    <x-button type="submit">Dodaj zapas</x-button>
                </form>
            @endif
        @endif
    </div>
</div>
