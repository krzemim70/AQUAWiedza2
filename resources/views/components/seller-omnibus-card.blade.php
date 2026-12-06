@props([
    'offer' => null,
    'seller' => null,
    'name' => null,
    'nip' => null,
    'address' => null,
    'contactEmail' => null,
    'contactPhone' => null,
    'open' => false,
    'framed' => true,
])

@php
    $sellerName = $name ?? $seller?->name ?? $offer?->shopName ?? '';
    $sellerNip = $nip ?? $seller?->nip ?? $offer?->shopNip ?? '';
    $sellerAddress = $address ?? $seller?->address ?? $offer?->shopAddress ?? null;
    $sellerEmail = $contactEmail ?? $seller?->contactEmail ?? $offer?->shopContactEmail ?? null;
    $sellerPhone = $contactPhone ?? $seller?->contactPhone ?? $offer?->shopContactPhone ?? null;
@endphp

<details {{ $attributes->class([
    'mt-2 text-sm',
    'rounded-lg border border-line bg-tint/60 px-4 py-2' => $framed,
    'border-t border-line pt-3' => ! $framed,
]) }} @if ($open) open @endif>
    <summary class="min-h-11 cursor-pointer py-2 font-semibold text-ink">Dane sprzedawcy i zasady zakupu</summary>
    <div class="space-y-2 pb-2 text-text-2">
        <p class="!mb-0 font-semibold text-ink">{{ $sellerName !== '' ? $sellerName : 'brak danych' }}</p>
        <p class="!mb-0">Sprzedawca jest przedsiębiorcą.</p>
        <dl class="!my-2">
            <div>
                <dt>NIP</dt>
                <dd>{{ $sellerNip !== '' ? $sellerNip : 'brak danych' }}</dd>
            </div>
            <div>
                <dt>Adres siedziby</dt>
                <dd class="wrap-break-word">{{ filled($sellerAddress) ? $sellerAddress : 'brak danych' }}</dd>
            </div>
            <div>
                <dt>Telefon</dt>
                <dd>
                    @if (filled($sellerPhone))
                        <a href="tel:{{ preg_replace('/\s+/', '', (string) $sellerPhone) }}" class="inline-flex min-h-11 items-center underline">{{ $sellerPhone }}</a>
                    @else
                        brak danych
                    @endif
                </dd>
            </div>
            <div>
                <dt>E-mail</dt>
                <dd class="wrap-break-word">
                    @if (filled($sellerEmail))
                        <a href="mailto:{{ $sellerEmail }}" class="inline-flex min-h-11 items-center underline">{{ $sellerEmail }}</a>
                    @else
                        brak danych
                    @endif
                </dd>
            </div>
        </dl>
        <p class="!mb-0">Aikwarium prowadzi konto i przekazuje rezerwację do sklepu. Stroną umowy sprzedaży jest wybrany sklep. Odpowiada za wydanie towaru przy odbiorze osobistym, paragon lub fakturę, rękojmię oraz reklamacje.</p>
    </div>
</details>
