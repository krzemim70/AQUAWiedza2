<section
    id="creator-step-6"
    class="creator-step-panel"
    x-show="step === 6"
    aria-labelledby="creator-heading-6"
>
    <h2 id="creator-heading-6" tabindex="-1" x-ref="stepHeading6">Lista zakupów i zapis planu</h2>
    <p class="creator-step-lead">Sprawdź zestaw z kroków 1-5, porównaj oferty sklepów w wybranym mieście i zapisz plan na koncie, aby zamienić go w zbiornik.</p>

    <div class="creator-notice">
        <dl class="!m-0">
            <div>
                <dt>Zbiornik</dt>
                <dd class="tabular-nums" x-text="displayVolumeText"></dd>
            </div>
            <div>
                <dt>Typ akwarium</dt>
                <dd x-text="tank.type"></dd>
            </div>
            <div>
                <dt>Pozycji na liście</dt>
                <dd class="tabular-nums" x-text="shoppingQuantityLabel"></dd>
            </div>
            <div>
                <dt>Zgodność</dt>
                <dd x-text="compatibilityVerdictLabel"></dd>
            </div>
        </dl>
    </div>

    <div class="creator-section-block">
        <div class="creator-field max-w-md">
            <label for="creator-step6-plan-name">Nazwa planu</label>
            <input
                id="creator-step6-plan-name"
                type="text"
                maxlength="100"
                placeholder="np. Akwarium w salonie"
                x-model="planName"
                :aria-invalid="Boolean(saveError && planName.trim() === '')"
                @input="scheduleSave()"
            >
        </div>
    </div>

    <div class="creator-section-block">
        <h3 class="creator-section-title">Wybrane pozycje</h3>

        <div class="empty-state" x-show="items.length === 0 && !foilShoppingLabel" x-cloak>
            <p class="m-0 font-semibold">Twoja lista jest jeszcze pusta.</p>
            <p class="mt-2 text-sm">Przejdź do kroku 2, 3, 4 lub 5, aby dodać wybrane gatunki, rośliny, sprzęt, dekoracje albo preparaty.</p>
            <button type="button" class="creator-add-btn mt-3" @click="goToStep(2)">Przejdź do wyboru fauny</button>
        </div>

        <div class="creator-summary-item" x-show="foilShoppingLabel" x-cloak>
            <span x-text="foilShoppingLabel"></span>
        </div>
        <template x-for="group in groupedSelectedItems" :key="group.area">
            <div class="creator-summary-group">
                <h4 class="text-base font-semibold text-ink" x-text="group.label + ' (' + group.items.length + ')'"></h4>
                <ul class="creator-summary-list divide-y divide-line">
                    <template x-for="item in group.items" :key="item.area + ':' + item.id">
                        <li class="creator-summary-item">
                            <div class="min-w-0 flex-1">
                                <p class="m-0 font-semibold text-ink">
                                    <template x-if="item.known">
                                        <a :href="catalogUrl(item.area, item.id)" target="_blank" rel="noopener" x-text="item.name"></a>
                                    </template>
                                    <template x-if="!item.known">
                                        <span x-text="item.name"></span>
                                    </template>
                                </p>
                                <p class="latin-name m-0 text-sm" lang="la" x-show="item.latin" x-text="item.latin"></p>
                                <p class="m-0 text-sm" :class="item.known ? 'text-muted' : 'text-danger font-semibold'" x-text="item.meta"></p>
                            </div>

                            <div class="flex items-center gap-2">
                                <div class="creator-qty-stepper">
                                    <button
                                        type="button"
                                        class="creator-qty-btn"
                                        :aria-label="'Zmniejsz ilość: ' + item.name"
                                        @click="stepQty(item.area, item.id, -1)"
                                    >−</button>
                                    <span class="creator-qty-value tabular-nums" x-text="item.qty + ' szt.'"></span>
                                    <button
                                        type="button"
                                        class="creator-qty-btn"
                                        :aria-label="'Zwiększ ilość: ' + item.name"
                                        @click="stepQty(item.area, item.id, 1)"
                                    >+</button>
                                </div>
                                <button
                                    type="button"
                                    class="creator-pill"
                                    :aria-label="'Usuń z listy: ' + item.name"
                                    @click="setQty(item.area, item.id, 0)"
                                >Usuń</button>
                            </div>
                        </li>
                    </template>
                </ul>
            </div>
        </template>
    </div>

    {{-- Oferty lokalnych sklepów --}}
    <div class="creator-section-block" aria-labelledby="creator-offers-heading">
        <h3 id="creator-offers-heading" class="creator-section-title">Oferty lokalnych sklepów</h3>
        <p x-ref="authDraftError" x-show="authDraftError" x-cloak tabindex="-1" role="alert"
           class="creator-notice creator-notice-warn" x-text="authDraftError"></p>

        <template x-if="!config.isAuthenticated && !config.guestOffersAllowed">
            <div class="creator-compat-box">
                <p class="m-0 font-semibold text-ink">Oferty sklepów dostępne po założeniu bezpłatnego konta Tank</p>
                <p class="mt-2 mb-0 text-sm text-text-2">
                    <span x-text="config.offersDeniedMessage || 'Ta funkcja wymaga zalogowania. Załóż bezpłatne konto Tank.'"></span>
                    Przed przejściem zapiszemy szkic w tej przeglądarce.
                </p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" @click="continueToAuth(config.shopping ? config.shoppingRegisterUrl : config.registerUrl)" class="creator-add-btn">Załóż bezpłatne konto Tank</button>
                    <button type="button" @click="continueToAuth(config.shopping ? config.shoppingLoginUrl : config.loginUrl)" class="creator-pill">Zaloguj się</button>
                </div>
            </div>
        </template>

        @if ($shopping)
            <p x-show="config.needsConsents">
                <button type="button" @click="continueToAuth(config.shoppingLoginUrl)" class="creator-pill">Zaakceptuj aktualne dokumenty i wróć do zakupów</button>
            </p>
        @endif

        <template x-if="config.isAuthenticated && !config.canOffers">
            <div class="creator-notice creator-notice-warn" role="alert">
                <p class="m-0 text-sm font-semibold" x-text="config.offersDeniedMessage || 'Oferty sklepów są obecnie niedostępne dla Twojego konta.'"></p>
            </div>
        </template>

        <template x-if="canViewOffers">
            <div>
                <div class="creator-toolbar">
                    <div class="creator-search-row">
                        <div class="creator-field creator-search-field">
                            <label for="creator-offers-city">{{ $shopping ? 'Miasto odbioru lub dowozu' : 'Miasto odbioru' }}</label>
                            <select
                                id="creator-offers-city"
                                x-model="offersCity"
                                @focus="loadCities()"
                                @change="changeOffersCity($event.target.value)"
                            >
                                <option value="" x-text="config.isAuthenticated ? 'Wszystkie miasta (brak zawężenia)' : 'Wybierz miasto…'"></option>
                                <template x-for="cityOption in offersCitiesList" :key="cityOption">
                                    <option :value="cityOption" x-text="cityOption"></option>
                                </template>
                            </select>
                            <small x-show="config.isAuthenticated && !config.userCity">
                                Możesz zapisać stałe miasto w <a :href="config.accountUrl">ustawieniach konta</a>.
                            </small>
                        </div>
                        <button
                            type="button"
                            class="creator-add-btn"
                            :disabled="offersLoading || items.length === 0"
                            :aria-describedby="items.length === 0 ? 'creator-offers-empty-hint' : null"
                            @click="loadCities(); fetchOffers()"
                        >
                            <span x-text="offersLoading ? 'Sprawdzanie ofert…' : (offersError ? 'Ponów' : 'Sprawdź oferty')"></span>
                        </button>
                    </div>
                    <p id="creator-offers-empty-hint" class="m-0 text-sm text-muted" x-show="items.length === 0" x-cloak>
                        Dodaj co najmniej jedną pozycję w krokach 2-5, aby sprawdzić oferty sklepów.
                    </p>
                </div>

                <div role="status" aria-live="polite">
                    <p class="sr-only" x-text="offersResult && !offersStale ? 'Znaleziono placówki: ' + offersResult.groups.length : ''"></p>
                    <div class="creator-notice" x-show="offersLoading" x-cloak>
                        <p class="m-0 text-sm">Pobieranie aktualnych ofert placówek…</p>
                    </div>

                    <div class="creator-notice" x-show="offersStale && !offersLoading" x-cloak>
                        <p class="m-0 text-sm">Wynik ofert jest nieaktualny. Sprawdź oferty ponownie.</p>
                    </div>
                </div>

                <div class="creator-notice creator-notice-warn" role="alert" x-show="citiesError" x-cloak>
                    <p class="m-0 text-sm">Nie udało się pobrać miast.</p>
                    <button type="button" class="creator-pill min-h-11" @click="loadCities()">Ponów pobieranie miast</button>
                </div>

                <div class="creator-notice creator-notice-warn" role="alert" x-show="offersError" x-cloak>
                    <p class="m-0 text-sm font-semibold" x-text="offersError"></p>
                </div>

                <div class="creator-notice" role="status" aria-live="polite" x-show="cartFeedback" x-cloak>
                    <p class="m-0 text-sm font-semibold text-ink" x-text="cartFeedback?.message"></p>
                    <div class="mt-3 flex flex-wrap gap-2" x-show="cartFeedback?.cartUrl">
                        <a :href="cartFeedback?.cartUrl" class="creator-add-btn">Przejdź do koszyka</a>
                    </div>
                </div>

                <div class="creator-notice creator-notice-warn" role="alert" x-show="cartError" x-cloak>
                    <p class="m-0 text-sm font-semibold" x-text="cartError"></p>
                </div>

                <template x-if="offersResult && !offersStale">
                    <div class="space-y-4">
                        <p class="m-0 text-sm text-text-2" x-show="offersResult.city">
                            {{ $shopping ? 'Odbiór lub dowóz lokalny dla miasta' : 'Oferty placówek z miasta' }}
                            <strong class="text-ink" x-text="offersResult.city"></strong>.
                        </p>
                        <p class="m-0 text-sm text-text-2" x-show="!offersResult.city">
                            Oferty ze wszystkich miast.
                        </p>

                        <div class="empty-state" x-show="(offersResult.groups ?? []).length === 0 && (offersResult.missing ?? []).length === 0">
                            <p class="m-0 font-semibold">Dodaj pozycje do listy, aby sprawdzić oferty sklepów.</p>
                        </div>

                        @if ($shopping)
                            <template x-if="offersByProduct.length">
                                <details class="creator-compat-box" open>
                                    <summary class="min-h-11 font-semibold">Porównaj oferty według produktu</summary>
                                    <template x-for="product in offersByProduct" :key="product.key">
                                        <div>
                                            <h4 x-text="product.name"></h4>
                                            <ol>
                                                <template x-for="offer in product.offers" :key="offer.offerId">
                                                    <li>
                                                        <a class="inline-flex min-h-11 items-center" :href="'#creator-location-' + offer.locationId" x-text="offer.locationLabel"></a>
                                                        <span class="tabular-nums" x-text="[offer.inStock ? 'Na stanie' : 'Dostępność do potwierdzenia', offer.variant, offer.priceFormatted + '/szt.'].filter(Boolean).join(' · ')"></span>
                                                    </li>
                                                </template>
                                            </ol>
                                        </div>
                                    </template>
                                </details>
                            </template>
                        @endif

                        <template x-for="group in (offersResult.groups ?? [])" :key="group.locationId">
                            <article class="space-y-3 border-t border-line pt-4" :id="'creator-location-' + group.locationId" tabindex="-1" :aria-label="'Placówka: ' + group.shop + ', ' + group.location">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div>
                                        <h4 class="m-0 text-base font-semibold text-ink" x-text="group.shop + ' | ' + group.location"></h4>
                                        <p class="m-0 text-sm text-muted" x-text="group.address + ', ' + group.city"></p>
                                        @if ($shopping)
                                            <p class="m-0 text-sm" x-show="!group.deliveryToCity">Odbiór w placówce</p>
                                            <p class="m-0 text-sm tabular-nums" x-show="group.deliveryEnabled">
                                                <span x-text="group.deliveryToCity ? 'Dowóz lokalny do wybranego miasta' : 'Dowóz lokalny według adresu'"></span>
                                                <span x-text="' · opłata ' + group.deliveryFeeFormatted"></span>
                                                <span x-show="group.deliveryFreeFromFormatted" x-text="' · bez opłaty od ' + group.deliveryFreeFromFormatted"></span>
                                            </p>
                                        @endif
                                        <p class="mt-1 mb-0 text-xs text-muted">
                                            <span class="font-semibold text-ink" x-text="group.shopRatingLabel"></span>
                                            · Opinie wyłącznie po odebranym zamówieniu.
                                            <a class="inline-flex min-h-11 items-center" :href="group.shopReviewsUrl" target="_blank" rel="noopener">Zobacz opinie</a>
                                        </p>
                                    </div>
                                    <div class="text-right">
                                        <span class="creator-fit-badge tabular-nums" x-text="'Pokrycie: ' + group.coveredCount + ' z ' + totalSelectedSpecies + ' poz.'"></span>
                                        <p class="mt-1 mb-0 text-sm font-semibold text-ink tabular-nums" x-text="'{{ $shopping ? 'Suma za dostępne sztuki w wybranych wariantach: ' : 'Suma dostępnych: ' }}' + group.totalFormatted"></p>
                                    </div>
                                </div>

                                <div class="table-scroll" tabindex="0" role="region" :aria-label="'Warianty w placówce ' + group.location">
                                    <table>
                                        <caption class="sr-only" x-text="'Oferty placówki ' + group.shop + ', ' + group.location"></caption>
                                        <thead>
                                            <tr>
                                                <th scope="col">Pozycja</th>
                                                <th scope="col">Wariant</th>
                                                <th scope="col">Ilość</th>
                                                @if ($shopping)
                                                    <th scope="col">Brak w wariancie</th>
                                                    <th scope="col" class="text-right">Cena za sztukę</th>
                                                    <th scope="col" class="text-right">Suma za dostępne sztuki</th>
                                                @else
                                                    <th scope="col" class="text-right">Cena</th>
                                                @endif
                                                <th scope="col"><span class="sr-only">Koszyk</span></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <template x-for="line in group.lines" :key="line.offerId">
                                                <tr>
                                                    <th scope="row">
                                                        <a :href="catalogUrl(line.area, line.id)" target="_blank" rel="noopener" x-text="line.name"></a>
                                                        @if ($shopping)
                                                            <span class="block text-xs" x-text="line.inStock ? 'Na stanie' : 'Dostępność do potwierdzenia'"></span>
                                                        @endif
                                                    </th>
                                                    <td>
                                                        <span x-text="line.variant || 'bez wariantu'"></span>
                                                        @if ($shopping)
                                                            <span class="block text-xs" x-show="line.selected">Wybrany do sumy</span>
                                                        @endif
                                                    </td>
                                                    <td class="tabular-nums">
                                                        @if ($shopping)
                                                            <span x-text="'Dostępne ' + line.takeQty + ' z ' + line.wanted + ' szt.'"></span>
                                                            <span class="block text-xs" x-show="line.freeQty > line.takeQty" x-text="'Oferta obejmuje ' + line.freeQty + ' szt.'"></span>
                                                        @else
                                                            <span x-text="line.freeQty + ' szt.'"></span>
                                                            <span class="block text-xs font-semibold text-danger" x-show="line.isPartial" x-text="'dostępne ' + line.freeQty + ' z ' + line.wanted"></span>
                                                        @endif
                                                    </td>
                                                    @if ($shopping)
                                                        <td class="tabular-nums" x-text="line.missingQty + ' szt.'"></td>
                                                    @endif
                                                    <td class="text-right tabular-nums">
                                                        <strong x-text="line.priceFormatted"></strong>
                                                        <template x-if="line.isPromo">
                                                            <span class="block text-xs">
                                                                <span class="inline-flex items-center rounded-md border border-aqua bg-aqua-50 px-2 py-1 font-semibold text-aqua-700" x-text="'Promocja do ' + line.promoEndsAt"></span>
                                                                <span class="block text-muted" x-text="line.lowestPriorLabel"></span>
                                                            </span>
                                                        </template>
                                                        <span class="block text-xs text-muted" x-text="'Ważna do ' + line.validTo"></span>
                                                    </td>
                                                    @if ($shopping)
                                                        <td class="text-right tabular-nums" x-text="line.totalFormatted"></td>
                                                    @endif
                                                    <td>
                                                        <template x-if="config.canCart">
                                                            <button
                                                                type="button"
                                                                class="creator-pill"
                                                                :disabled="cartPending"
                                                                :aria-label="'Do koszyka: ' + line.name + ', ' + line.takeQty + ' szt.'"
                                                                @click="addOffersToCart([line])"
                                                            >
                                                                <span x-text="'Do koszyka (' + line.takeQty + ')'"></span>
                                                            </button>
                                                        </template>
                                                    </td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>

                                <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                    <template x-if="config.canCart">
                                        <button
                                            type="button"
                                            class="creator-add-btn"
                                            :disabled="cartPending"
                                            @click="addLocationToCart(group)"
                                        >
                                            <span x-text="cartPending ? 'Dodawanie do koszyka…' : 'Dodaj dostępne pozycje z tej placówki do koszyka'"></span>
                                        </button>
                                    </template>
                                    <template x-if="!config.isAuthenticated">
                                        <button type="button" @click="continueToAuth(config.shopping ? config.shoppingLoginUrl : config.loginUrl)" class="creator-pill">Zaloguj się, aby dodać do koszyka</button>
                                    </template>
                                </div>
                            </article>
                        </template>

                        <div class="creator-compat-box" x-show="(offersResult.missing ?? []).length > 0">
                            <h4 class="m-0 text-base font-semibold text-ink">Pozycje bez dostępnych ofert</h4>
                            <p class="mt-1 mb-3 text-sm text-text-2">
                                <span x-show="offersResult.city">Dla tych pozycji brakuje obecnie aktywnych ofert w wybranym mieście.</span>
                                <span x-show="!offersResult.city">Dla tych pozycji brakuje obecnie aktywnych ofert w sklepach.</span>
                            </p>
                            <ul class="creator-compat-list divide-y divide-line">
                                <template x-for="item in (offersResult.missing ?? [])" :key="item.area + ':' + item.id">
                                    <li class="creator-compat-item flex flex-wrap items-center justify-between gap-3">
                                        <div>
                                            <p class="m-0 font-semibold text-ink">
                                                <a :href="catalogUrl(item.area, item.id)" target="_blank" rel="noopener" x-text="item.name"></a>
                                                <span class="text-sm font-normal text-muted tabular-nums" x-text="'(' + item.wanted + ' szt.)'"></span>
                                            </p>
                                            <p class="m-0 text-xs text-muted" x-text="item.areaLabel"></p>
                                            <p class="field-error" role="alert" x-show="watchErrorFor(item.area, item.id)" x-text="watchErrorFor(item.area, item.id)"></p>
                                        </div>

                                        <div>
                                            <template x-if="isWatched(item.area, item.id)">
                                                <div class="flex flex-wrap items-center gap-2 text-sm" role="status" aria-live="polite">
                                                    <span class="font-semibold text-aqua-700">Obserwujesz ten rekord.</span>
                                                    <a :href="config.watchesUrl" class="creator-pill">Moje obserwacje</a>
                                                </div>
                                            </template>
                                            <template x-if="!isWatched(item.area, item.id) && config.canWatch">
                                                <button
                                                    type="button"
                                                    class="creator-pill"
                                                    :disabled="isWatchPending(item.area, item.id)"
                                                    :aria-label="'Daj znać, gdy będzie dostępne: ' + item.name"
                                                    @click="watchMissingItem(item)"
                                                >
                                                    <x-heroicon-o-bell class="icon" aria-hidden="true" />
                                                    <span x-text="isWatchPending(item.area, item.id) ? 'Zapisywanie…' : 'Daj znać, gdy będzie dostępne'"></span>
                                                </button>
                                            </template>
                                            <template x-if="!isWatched(item.area, item.id) && !config.isAuthenticated">
                                                <button type="button" @click="continueToAuth(config.shopping ? config.shoppingRegisterUrl : config.registerUrl)" class="creator-pill">
                                                    <x-heroicon-o-bell class="icon" aria-hidden="true" />
                                                    Załóż konto, by otrzymać powiadomienie
                                                </button>
                                            </template>
                                        </div>
                                    </li>
                                </template>
                            </ul>
                        </div>
                    </div>
                </template>
            </div>
        </template>
    </div>

    {{-- Zapis planu na koncie i konwersja w zbiornik --}}
    <div class="creator-section-block" aria-labelledby="creator-save-heading">
        <h3 id="creator-save-heading" class="creator-section-title">Zapis planu i utworzenie zbiornika</h3>

        <div class="creator-notice" role="status" aria-live="polite" x-show="actionPromptNote" x-cloak>
            <p class="m-0 text-sm font-semibold" x-text="actionPromptNote"></p>
        </div>

        <template x-if="!config.isAuthenticated">
            <div class="creator-compat-box">
                <p class="m-0 font-semibold text-ink">Zapisz plan na swoim koncie Aikwarium</p>
                <p class="mt-2 mb-0 text-sm text-text-2">
                    Po zalogowaniu przeniesiemy Twój obecny szkic z przeglądarki na konto, aby zapisać go jako plan i utworzyć z niego zbiornik.
                </p>
                <div class="mt-4 flex flex-wrap gap-2">
                    <button type="button" @click="continueToAuth(config.loginUrl)" class="creator-add-btn">Zaloguj się, aby zapisać plan</button>
                    <button type="button" @click="continueToAuth(config.registerUrl)" class="creator-pill">Załóż bezpłatne konto</button>
                </div>
            </div>
        </template>

        <template x-if="config.isAuthenticated && config.needsConsents">
            <div class="creator-compat-box">
                <p class="m-0 font-semibold text-ink">Wymagana akceptacja aktualnych dokumentów</p>
                <p class="mt-2 mb-0 text-sm text-text-2">
                    Przed zapisaniem planu na koncie potwierdź aktualny regulamin i politykę prywatności. Szkic w przeglądarce zostanie zachowany.
                </p>
                <div class="mt-4">
                    <button type="button" @click="continueToAuth(config.consentsUrl)" class="creator-add-btn">Przejdź do zgód i wróć do zapisu</button>
                </div>
            </div>
        </template>

        <template x-if="config.isAuthenticated && !config.needsConsents">
            <div class="space-y-4">
                <div class="creator-notice creator-notice-warn" role="alert" x-show="saveError" x-cloak>
                    <p class="m-0 text-sm font-semibold" x-text="saveError"></p>
                    <div class="mt-3 flex flex-wrap gap-2" x-show="saveCode === 'plan_limit'">
                        <template x-for="draft in draftPlans" :key="draft.id">
                            <button
                                type="button"
                                class="creator-add-btn"
                                :disabled="planSaving"
                                @click="savePlan(draft.id, draft.revision)"
                            >
                                <span x-text="'Zastąp obecny szkic „' + draft.name + '”'"></span>
                            </button>
                        </template>
                        <a :href="config.plansUrl" class="creator-pill">Przejdź do listy planów</a>
                    </div>
                </div>

                <div class="creator-notice" role="status" aria-live="polite" x-show="savedPlan" x-cloak>
                    <p class="m-0 text-sm font-semibold text-ink" x-text="savedPlan?.message"></p>
                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <a :href="savedPlan?.planUrl" class="creator-pill">Otwórz zapisany plan</a>
                        <a :href="savedPlan?.creatorUrl" class="creator-pill">Otwórz w kreatorze</a>
                        <button
                            type="button"
                            class="creator-add-btn"
                            :disabled="converting || Boolean(convertedTank)"
                            @click="convertSavedPlan()"
                        >
                            <span x-text="converting ? 'Tworzenie zbiornika…' : 'Utwórz akwarium z planu'"></span>
                        </button>
                    </div>
                </div>

                <div class="creator-notice creator-notice-warn" role="alert" x-show="convertError" x-cloak>
                    <p class="m-0 text-sm font-semibold" x-text="convertError"></p>
                </div>

                <div class="creator-notice" role="status" aria-live="polite" x-show="convertedTank" x-cloak>
                    <p class="m-0 text-sm font-semibold text-ink" x-text="convertedTank?.message"></p>
                    <div class="mt-3">
                        <a :href="convertedTank?.tankUrl" class="creator-add-btn">Przejdź do zbiornika</a>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3" x-show="config.canPlan">
                    <button
                        type="button"
                        class="creator-add-btn"
                        :disabled="planSaving || planReadOnly"
                        :aria-describedby="planReadOnly ? 'creator-save-readonly-hint' : null"
                        @click="savePlan()"
                    >
                        <span x-text="planSaving ? 'Zapisywanie planu…' : (openedPlanId ? 'Zapisz zmiany w planie' : 'Zapisz plan na koncie')"></span>
                    </button>
                    <a :href="config.plansUrl" class="creator-pill">Moje plany</a>
                </div>
                <p id="creator-save-readonly-hint" class="m-0 text-sm text-muted" x-show="config.canPlan && planReadOnly" x-cloak>
                    Zapis jest zablokowany dla planu tylko do odczytu lub z nieobsługiwaną wersją układu.
                </p>
            </div>
        </template>
    </div>

    <div class="creator-step-footer">
        <button type="button" class="creator-pill" @click="goToStep(5)">
            <x-heroicon-o-arrow-left class="icon" aria-hidden="true" /> Wstecz: Pielęgnacja
        </button>
        <button type="button" class="creator-pill" @click="goToStep(1)">
            Wróć do kroku 1
        </button>
    </div>
</section>
