@extends('layouts.public')

@section('title', 'Zamówienie | Aikwarium')

@section('content')
    @php
        $tz = config('app.display_timezone');
        $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $nb = "\u{00A0}";
        $isAtPickup = $order->payment_mode === \App\Domain\Shops\Models\PaymentMode::AtPickup;
        $isDelivery = $order->isDelivery();
        $isShipping = $order->isShipping();
        $snapshot = is_array($order->seller_snapshot) ? $order->seller_snapshot : null;
        $sellerName = $snapshot !== null ? ($snapshot['name'] ?? $order->shop->name) : $order->shop->name;
        $sellerNip = $snapshot !== null ? ($snapshot['nip'] ?? '') : $order->shop->nip;
        $sellerAddress = $snapshot !== null ? ($snapshot['address'] ?? null) : $order->shop->address;
        $sellerEmail = $snapshot !== null ? ($snapshot['email'] ?? null) : $order->shop->contact_email;
        $sellerPhone = $snapshot !== null ? ($snapshot['phone'] ?? null) : $order->shop->contact_phone;
        $sellerReturnPolicy = $snapshot !== null ? ($snapshot['return_policy'] ?? $order->shop->return_policy) : $order->shop->return_policy;
        $hasAdjustedItems = $order->items->contains(fn ($item) => $item->qty_confirmed !== null && $item->qty_confirmed !== $item->qty);
        $deliveryAddress = $order->contactVisible() ? $order->contact?->formattedDeliveryAddress() : null;
        $deliveryDistanceKm = $order->contactVisible() ? $order->contact?->delivery_distance_km : null;
        $shippingRecipient = $order->contactVisible() ? $order->contact?->shipping_recipient_name : null;
        $shippingAddress = $order->contactVisible() ? $order->contact?->formattedShippingAddress() : null;
        $shippingPhone = $order->contactVisible() ? $order->contact?->shipping_phone : null;
        $hasPrimaryAction = ($order->state === \App\Domain\Shops\Models\OrderState::Confirmed && ! $isAtPickup && ($canPayOnline ?? false))
            || $order->state === \App\Domain\Shops\Models\OrderState::AwaitingCustomer
            || ($canReview ?? false);
    @endphp

    <p><a href="{{ route('orders.index') }}" class="inline-flex min-h-11 items-center">Wszystkie zamówienia</a></p>
    <h1>Zamówienie w sklepie {{ $sellerName }}</h1>

    @if (session('status'))
        <x-alert role="status" aria-live="polite">{{ session('status') }}</x-alert>
    @endif
    @if ($errors->any())
        <x-alert type="error" role="alert">{{ $errors->first() }}</x-alert>
    @endif

    <x-card class="mb-6">
        <h2>{{ $order->state->label() }}</h2>
        <p><strong>Tryb oferty:</strong> {{ $order->fulfilment_mode->label() }}.</p>
        <p><strong>Metoda realizacji:</strong> {{ $order->fulfilment_method->label() }}@if ($isShipping && $order->shipping_method_name) ({{ $order->shipping_method_name }})@endif.</p>
        @if ($isDelivery && $deliveryAddress !== null)
            <p>
                <strong>Adres dostawy:</strong> {{ $deliveryAddress }}@if ($deliveryDistanceKm !== null) ({{ \App\Domain\Shops\LocalDelivery::formatKm($deliveryDistanceKm) }}{{ $nb }}km od placówki)@endif.
            </p>
        @elseif ($isShipping && $shippingAddress !== null)
            <p>
                <strong>Adres dostawy:</strong>
                @if ($shippingRecipient){{ $shippingRecipient }}, @endif{{ $shippingAddress }}@if ($shippingPhone) (tel. {{ $shippingPhone }})@endif.
            </p>
        @endif
        @if ($isShipping && ($order->shipping_carrier !== null || $order->tracking_number !== null))
            <div class="my-4 rounded-lg border border-aqua bg-aqua-50 p-4">
                <p class="!mt-0 !mb-1 text-sm font-semibold text-ink">Informacje o przesyłce</p>
                @if ($order->shipping_carrier)
                    <p class="!mb-1 text-sm"><strong>Przewoźnik:</strong> {{ $order->shipping_carrier }}</p>
                @endif
                @if ($order->tracking_number)
                    <p class="!mb-1 flex flex-wrap items-center gap-3 text-sm">
                        <span><strong>Numer przesyłki:</strong> <strong id="tracking-number" class="tabular-nums">{{ $order->tracking_number }}</strong></span>
                        <x-button type="button" variant="secondary" data-copy-text="{{ $order->tracking_number }}" data-copy-status="copy-tracking-status" data-copy-message="Skopiowano numer przesyłki.">Kopiuj numer przesyłki</x-button>
                    </p>
                    <p id="copy-tracking-status" class="mt-1 mb-0 text-sm font-medium text-aqua-700 empty:hidden" role="status" aria-live="polite"></p>
                @endif
                @if ($order->shipped_at)
                    <p class="!mb-0 text-xs text-muted">
                        Data wysłania: <time class="tabular-nums" datetime="{{ $order->shipped_at->toIso8601String() }}">{{ $order->shipped_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time>
                    </p>
                @endif
            </div>
        @endif
        @if ($isAtPickup)
            <p><strong>Płatność w sklepie przy odbiorze osobistym</strong> (gotówką lub kartą przy wydaniu towaru).</p>
        @else
            <p><strong>Sposób płatności:</strong> {{ $order->payment_mode->label() }}.</p>
        @endif

        @if ($order->state === \App\Domain\Shops\Models\OrderState::New)
            <p>Sklep jeszcze nie zdecydował. Dostępna ilość może się zmienić do czasu decyzji sklepu.</p>
            @if ($order->decision_due_at)
                <p>Termin decyzji sklepu: <strong class="tabular-nums"><time datetime="{{ $order->decision_due_at->toIso8601String() }}">{{ $order->decision_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></strong>.</p>
            @endif
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::AwaitingCustomer)
            <p>Sklep zaproponował zmienioną ilość. Zapoznaj się ze szczegółami korekty poniżej i zdecyduj, czy akceptujesz zmianę.</p>
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Rejected)
            <p>Powód odrzucenia: {{ $order->rejection_code === 'inne' ? $order->note : (\App\Domain\Shops\Models\Order::REJECTION_CODES[$order->rejection_code] ?? 'brak danych') }}</p>
            <p>Numer sprawy: <strong class="tabular-nums">{{ $order->ean13 }}</strong></p>
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Confirmed)
            @if ($isAtPickup)
                <p>Zamówienie potwierdzone i zarezerwowane przez sklep. Poczekaj na informację o gotowości do odbioru. Zapłacisz na miejscu przy odbiorze osobistym.</p>
            @elseif ($order->isInStock())
                <p>Towar został zarezerwowany w magazynie sklepu. Dokończ płatność online, aby sklep rozpoczął kompletację zamówienia.</p>
                @if ($order->payment_due_at)
                    <p>Termin opłacenia: <strong class="tabular-nums"><time datetime="{{ $order->payment_due_at->toIso8601String() }}">{{ $order->payment_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></strong> (po upływie terminu rezerwacja zostanie zwolniona).</p>
                @endif
                <div class="my-4 flex flex-wrap gap-3">
                    @if ($canPayOnline ?? false)
                        <form method="POST" action="{{ route('orders.pay', $order->id) }}">
                            @csrf
                            <x-button type="submit">Opłać zamówienie online</x-button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('orders.close', $order->id) }}">
                        @csrf
                        <x-button type="submit" variant="secondary">Rezygnuję z zamówienia</x-button>
                    </form>
                </div>
            @else
                <p>
                    @if ($isShipping)
                        Zamówienie potwierdzone. Opłać zamówienie online, aby sklep nadał przesyłkę kurierską.
                    @elseif ($isDelivery)
                        Zamówienie potwierdzone. Opłać zamówienie online, aby sklep przygotował je do dowozu lokalnego.
                    @else
                        Zamówienie potwierdzone. Zapłać przelewem poza platformą i odbierz towar osobiście.
                    @endif
                </p>
                @if ($canPayOnline ?? false)
                    <div class="my-4">
                        <form method="POST" action="{{ route('orders.pay', $order->id) }}">
                            @csrf
                            <x-button type="submit">Opłać zamówienie online</x-button>
                        </form>
                    </div>
                @endif
            @endif
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Paid)
            <p>Zamówienie zostało opłacone online (<span class="tabular-nums">{{ $money($order->paid_grosze) }}</span>). Sklep przygotuje towar {{ $isShipping ? 'do wysyłki kurierskiej' : ($isDelivery ? 'do dowozu lokalnego' : 'do odbioru osobistego') }}.</p>
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Preparing)
            <p>Sklep przygotowuje Twoje zamówienie {{ $isShipping ? 'do wysyłki kurierskiej' : ($isDelivery ? 'do dowozu lokalnego' : 'do odbioru osobistego') }}.</p>
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Shipped)
            <p>Sklep nadał Twoją przesyłkę kurierską. Szczegóły przewoźnika i numer przesyłki znajdziesz powyżej.</p>
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Ready)
            @if ($isDelivery)
                <p>Zamówienie jest gotowe do dowozu lokalnego na adres: {{ $deliveryAddress ?? 'brak danych' }}.</p>
            @else
                <p>Odbiór osobisty: {{ $order->location->name }}, {{ $order->location->address }}, {{ $order->location->city }}@if ($order->location->opening_hours) ({{ $order->location->opening_hours }})@endif.</p>
                @if ($order->pickup_due_at)
                    <p>Termin odbioru: <strong class="tabular-nums"><time datetime="{{ $order->pickup_due_at->toIso8601String() }}">{{ $order->pickup_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></strong>.</p>
                @endif
            @endif
            @if (! $isAtPickup && $order->pickup_code_encrypted !== null)
                <p>Twój 6-cyfrowy kod odbioru (podaj {{ $isDelivery ? 'przy odbiorze przesyłki' : 'sprzedawcy przy ladzie' }}): <strong id="pickup-code" class="tabular-nums">{{ $order->pickup_code_encrypted }}</strong></p>
            @endif
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::PickedUp)
            <p>{{ $isShipping ? 'Przesyłka została doręczona.' : ($isDelivery ? 'Zamówienie zostało dostarczone.' : 'Zamówienie zostało odebrane w sklepie.') }}</p>
        @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Closed)
            @if ($order->note)
                <p>Powód zamknięcia: {{ $order->note }}</p>
            @endif
            @if ($order->refunded_grosze > 0)
                <p>Zwrócona kwota: <strong class="tabular-nums">{{ $money($order->refunded_grosze) }}</strong>.</p>
            @elseif ($order->refunds->isNotEmpty())
                <p>Zlecono automatyczny zwrot: <strong class="tabular-nums">{{ $money((int) $order->refunds->sum('amount_grosze')) }}</strong>.</p>
            @endif
        @endif

        @if ($order->ean13 && $order->state !== \App\Domain\Shops\Models\OrderState::Rejected)
            @if ($isAtPickup)
                <p class="flex flex-wrap items-center gap-3">
                    <span>Numer rezerwacji (EAN-13): <strong id="order-number" class="tabular-nums">{{ $order->ean13 }}</strong></span>
                    <x-button type="button" variant="secondary" data-copy-text="{{ $order->ean13 }}" data-copy-status="copy-order-status" data-copy-message="Skopiowano numer zamówienia.">Kopiuj numer zamówienia</x-button>
                </p>
                <p id="copy-order-status" class="mt-1 text-sm font-medium text-aqua-700 empty:hidden" role="status" aria-live="polite"></p>
                <p class="mb-0">Kwota do zapłaty przy odbiorze: <strong class="tabular-nums">{{ $money($order->total_grosze) }}</strong>. Sprzedawca: {{ $sellerName }}.</p>
            @else
                <p class="flex flex-wrap items-center gap-3">
                    <span>Numer zamówienia i tytuł przelewu: <strong id="order-number" class="tabular-nums">{{ $order->ean13 }}</strong></span>
                    <x-button type="button" variant="secondary" data-copy-text="{{ $order->ean13 }}" data-copy-status="copy-order-status" data-copy-message="Skopiowano tytuł przelewu.">Kopiuj tytuł przelewu</x-button>
                </p>
                <p id="copy-order-status" class="mt-1 text-sm font-medium text-aqua-700 empty:hidden" role="status" aria-live="polite"></p>
                <p class="mb-0">Kwota: <strong class="tabular-nums">{{ $money($order->total_grosze) }}</strong>. Odbiorca: {{ $sellerName }}.</p>
            @endif
        @endif
    </x-card>

    @if ($order->state === \App\Domain\Shops\Models\OrderState::AwaitingCustomer)
        @php $proposedTotal = $order->items->sum(fn ($item) => $item->price_grosze * (int) ($item->qty_confirmed ?? 0)) + $order->delivery_fee_grosze + $order->shipping_fee_grosze; @endphp
        <x-card class="mb-6 border-aqua bg-aqua-50/50" role="region" aria-labelledby="adjustment-heading">
            <h2 id="adjustment-heading">Propozycja korekty ilości</h2>
            @if ($order->adjustment_reason)
                <p><strong>Powód od sklepu:</strong> {{ $order->adjustment_reason }}</p>
            @endif
            @if ($order->customer_due_at)
                <p>Termin ważności propozycji: <strong class="tabular-nums"><time datetime="{{ $order->customer_due_at->toIso8601String() }}">{{ $order->customer_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></strong> (po upływie terminu rezerwacja zostanie automatycznie zamknięta).</p>
            @endif
            <div class="table-scroll">
                <table>
                    <caption class="sr-only">Propozycja korekty ilości zamówienia</caption>
                    <thead>
                        <tr>
                            <th scope="col">Pozycja</th>
                            <th scope="col" class="text-right">Cena</th>
                            <th scope="col" class="text-right">Zamówiono</th>
                            <th scope="col" class="text-right">Dostępne</th>
                            <th scope="col" class="text-right">Nowa wartość</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($order->items as $item)
                            @php $availableQty = (int) ($item->qty_confirmed ?? 0); @endphp
                            <tr>
                                <td>{{ $item->name }}@if ($item->variant !== '') ({{ $item->variant }})@endif</td>
                                <td class="text-right tabular-nums">{{ $money($item->price_grosze) }}</td>
                                <td class="text-right tabular-nums">{{ $item->qty }}</td>
                                <td class="text-right tabular-nums"><strong>{{ $availableQty }}</strong></td>
                                <td class="text-right tabular-nums">{{ $money($item->price_grosze * $availableQty) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="mt-4"><strong class="tabular-nums">Nowa kwota zamówienia: {{ $money($proposedTotal) }}</strong> (poprzednio: <span class="tabular-nums">{{ $money($order->total_grosze) }}</span>).</p>
            <div class="flex flex-wrap gap-3">
                <form method="POST" action="{{ route('orders.accept-adjustment', $order->id) }}">
                    @csrf
                    <x-button type="submit">Akceptuję zmienioną ilość i kwotę</x-button>
                </form>
                <form method="POST" action="{{ route('orders.close', $order->id) }}">
                    @csrf
                    <x-button type="submit" variant="secondary">Rezygnuję z zamówienia</x-button>
                </form>
            </div>
        </x-card>
    @endif

    @if ($canReview)
        <p><x-button :href="route('orders.review.create', $order->id)">Oceń sklep</x-button></p>
    @endif

    @if ($order->state === \App\Domain\Shops\Models\OrderState::PickedUp)
        <form method="POST" action="{{ route('orders.reorder', $order->id) }}" class="mb-6">
            @csrf
            <x-button type="submit" variant="secondary">Zamów ponownie</x-button>
        </form>
    @endif

    <x-card class="mb-6">
        <h2>Dane sprzedawcy</h2>
        <x-seller-omnibus-card
            :name="$sellerName"
            :nip="$sellerNip"
            :address="$sellerAddress"
            :contact-email="$sellerEmail"
            :contact-phone="$sellerPhone"
            :return-policy="$sellerReturnPolicy"
            :open="true"
            :framed="false"
        />
    </x-card>

    @if ($order->contactVisible() && $order->invoice !== null)
        <x-card class="mb-6">
            <h2>Dane do faktury</h2>
            <p>Dane przekazane sklepowi przed wystawieniem paragonu fiskalnego z NIP:</p>
            <dl>
                <div>
                    <dt>NIP nabywcy</dt>
                    <dd>{{ $order->invoice->buyer_nip }}</dd>
                </div>
                <div>
                    <dt>Nazwa firmy</dt>
                    <dd>{{ $order->invoice->company_name }}</dd>
                </div>
                <div>
                    <dt>Adres siedziby</dt>
                    <dd class="wrap-break-word">{{ $order->invoice->address }}</dd>
                </div>
            </dl>
        </x-card>
    @endif

    <x-card class="mb-6">
        <h2>Pozycje</h2>
        <div class="table-scroll">
            <table>
                <caption class="sr-only">Pozycje zamówienia</caption>
                <thead>
                    <tr>
                        <th scope="col">Pozycja</th>
                        <th scope="col" class="text-right">Cena</th>
                        @if ($hasAdjustedItems)
                            <th scope="col" class="text-right">Zamówiono</th>
                            <th scope="col" class="text-right">Potwierdzono</th>
                        @else
                            <th scope="col" class="text-right">Ilość</th>
                        @endif
                        <th scope="col" class="text-right">Razem</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($order->items as $item)
                        @php $effectiveQty = $order->state !== \App\Domain\Shops\Models\OrderState::AwaitingCustomer && $item->qty_confirmed !== null ? $item->qty_confirmed : $item->qty; @endphp
                        <tr>
                            <td>{{ $item->name }}@if ($item->variant !== '') ({{ $item->variant }})@endif</td>
                            <td class="text-right tabular-nums">{{ $money($item->price_grosze) }}</td>
                            <td class="text-right tabular-nums">{{ $item->qty }}</td>
                            @if ($hasAdjustedItems)
                                <td class="text-right tabular-nums">{{ $item->qty_confirmed ?? 'brak danych' }}</td>
                            @endif
                            <td class="text-right tabular-nums">{{ $money($item->price_grosze * $effectiveQty) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($isDelivery)
            <p class="mt-4 mb-1">
                Opłata za dowóz:
                <strong class="tabular-nums">{{ $order->delivery_fee_grosze > 0 ? $money($order->delivery_fee_grosze) : 'Darmowy dowóz ('.$money(0).')' }}</strong>
            </p>
        @elseif ($isShipping)
            <p class="mt-4 mb-1">
                Koszt wysyłki{{ $order->shipping_method_name ? ' ('.$order->shipping_method_name.')' : '' }}:
                <strong class="tabular-nums">{{ $order->shipping_fee_grosze > 0 ? $money($order->shipping_fee_grosze) : 'Darmowa wysyłka ('.$money(0).')' }}</strong>
            </p>
        @endif
        <p class="{{ ($isDelivery || $isShipping) ? 'mt-1' : 'mt-4' }} mb-0"><strong class="tabular-nums">Suma: {{ $money($order->total_grosze) }}</strong></p>
    </x-card>

    <x-card id="wiadomosci" class="mb-6" role="region" aria-labelledby="order-messages-heading">
        <h2 id="order-messages-heading">Wiadomości ze sklepem</h2>
        <div class="order-messages-list" role="log" aria-live="polite" aria-relevant="additions text">
            @if ($order->messages->isEmpty())
                <p class="text-muted">Brak wiadomości w tym zamówieniu. Możesz zadać pytanie sklepowi poniżej.</p>
            @else
                <ol class="order-messages-thread">
                    @foreach ($order->messages as $message)
                        <li class="order-message-item order-message-{{ $message->author_role->value }}">
                            <p class="order-message-meta">
                                <strong>{{ $message->author_role === \App\Domain\Shops\Models\OrderMessageAuthor::Customer ? 'Ty' : ($message->author_role === \App\Domain\Shops\Models\OrderMessageAuthor::Shop ? $sellerName : 'System') }}</strong>
                                · <time datetime="{{ $message->created_at->toIso8601String() }}">{{ $message->created_at->timezone($tz)->format('d.m.Y H:i') }}</time>
                                @if ($message->author_role === \App\Domain\Shops\Models\OrderMessageAuthor::Customer)
                                    · <span>{{ $message->read_at !== null ? 'Przeczytano przez sklep' : 'Wysłano' }}</span>
                                @endif
                            </p>
                            @if ($message->bodyVisible($order))
                                <p class="order-message-body">{{ $message->body }}</p>
                            @else
                                <p class="order-message-body text-muted"><em>Treść wiadomości usunięta po okresie przechowywania.</em></p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>

        @if ($canSendMessage ?? false)
            <form method="POST" action="{{ route('orders.messages.store', $order->id) }}" class="mt-4">
                @csrf
                <div class="field">
                    <label for="order-message-body">Napisz wiadomość do sklepu</label>
                    <textarea
                        id="order-message-body"
                        name="body"
                        rows="3"
                        maxlength="{{ $messageMaxLength ?? 1000 }}"
                        required
                        aria-describedby="order-message-help{{ $errors->has('body') ? ' order-message-error' : '' }}"
                        @error('body') aria-invalid="true" @enderror
                    >{{ old('body') }}</textarea>
                    <p id="order-message-help"><small>Maksymalnie {{ $messageMaxLength ?? 1000 }} znaków. Linki wyświetlają się jako zwykły tekst.</small></p>
                    @error('body')
                        <p id="order-message-error" class="field-error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                <x-button type="submit" :variant="$hasPrimaryAction ? 'secondary' : 'primary'">Wyślij wiadomość</x-button>
            </form>
        @else
            <p class="mt-4 mb-0 text-muted">{{ $sendMessageReason ?? 'Wysyłanie nowych wiadomości jest zablokowane. Wątek jest dostępny wyłącznie do odczytu.' }}</p>
        @endif
    </x-card>

    <x-card class="mb-6">
        <h2>Przebieg</h2>
        <ol>
            @foreach ($order->events as $event)
                <li>
                    <time class="tabular-nums" datetime="{{ $event->occurred_at->toIso8601String() }}">{{ $event->occurred_at->timezone($tz)->format('d.m.Y H:i') }}</time>: {{ $event->to_state->label() }}
                </li>
            @endforeach
        </ol>
    </x-card>

    @if ($order->state === \App\Domain\Shops\Models\OrderState::New)
        <form method="POST" action="{{ route('orders.close', $order->id) }}" data-confirm="Wycofać to zamówienie?">
            @csrf
            <x-button type="submit" variant="secondary">Wycofaj zamówienie</x-button>
        </form>
    @endif
@endsection
