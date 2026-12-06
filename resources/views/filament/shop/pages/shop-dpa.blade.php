@push('styles')
    <style>
        .shop-dpa {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.5rem;
            min-width: 0;
        }
        .shop-dpa-status {
            background: #fff;
            border: 1px solid var(--color-line, #e3e9e7);
            border-radius: 1rem;
            padding: 1.25rem 1.5rem;
            display: grid;
            gap: .5rem;
        }
        .shop-dpa-status--ok {
            border-color: #2f8f88;
        }
        .shop-dpa-status--warn {
            border-color: #b45309;
        }
        .shop-dpa-meta {
            color: var(--color-muted, #566360);
            font-size: .925rem;
        }
        .shop-dpa-body {
            line-height: 1.65;
            white-space: pre-line;
        }
        .shop-dpa-form {
            display: grid;
            gap: 1rem;
            justify-items: start;
            margin-top: 1.5rem;
            padding-top: 1.25rem;
            border-top: 1px solid var(--color-line, #e3e9e7);
        }
        .shop-dpa-check {
            display: flex;
            align-items: flex-start;
            gap: .75rem;
            min-height: 2.75rem;
            cursor: pointer;
        }
        .shop-dpa-check input {
            flex: none;
            width: 1.25rem;
            height: 1.25rem;
            margin-top: .15rem;
        }
        .shop-dpa-button {
            background: var(--color-ink, #14201f);
            border: 1px solid transparent;
            border-radius: 999px;
            color: #fff;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            font-weight: 600;
            min-height: 2.75rem;
            padding: .6rem 1.35rem;
        }
        .shop-dpa-button:hover {
            text-decoration: underline;
        }
        .shop-dpa :focus-visible {
            outline: 3px solid var(--color-focus, #2f8f88);
            outline-offset: 3px;
        }
        .shop-dpa-error {
            color: var(--color-danger, #943432);
        }
        .shop-dpa-table {
            width: 100%;
            text-align: start;
        }
        .shop-dpa-table :is(th, td) {
            border-top: 1px solid var(--color-line, #e3e9e7);
            padding: .65rem .5rem;
            vertical-align: top;
        }
    </style>
@endpush

<x-filament-panels::page>
    @php
        $tz = (string) config('app.display_timezone');
    @endphp

    <div class="shop-dpa">
        <div
            class="shop-dpa-status {{ $acceptance !== null ? 'shop-dpa-status--ok' : 'shop-dpa-status--warn' }}"
            role="status"
            aria-live="polite"
        >
            @if (session('shop_dpa_accepted'))
                <p class="font-semibold">Zapisano akceptację umowy powierzenia przetwarzania danych.</p>
            @endif

            @if ($acceptance !== null)
                <h2 class="text-lg font-semibold">
                    Aktualna wersja umowy powierzenia ({{ $dpa['version'] }}) jest zaakceptowana
                </h2>
                <p class="shop-dpa-meta">
                    Zaakceptowano {{ $acceptance->accepted_at->copy()->timezone($tz)->format('d.m.Y H:i') }}
                    @if ($acceptance->acceptedBy !== null)
                        przez {{ $acceptance->acceptedBy->name }} ({{ $acceptance->acceptedBy->email }})
                    @endif
                    .
                </p>
            @else
                <h2 class="text-lg font-semibold">
                    Wymagana akceptacja aktualnej umowy powierzenia RODO (wersja {{ $dpa['version'] }})
                </h2>
                <p class="shop-dpa-meta">
                    Przed rozpoczęciem pracy w module „Sklep i Magazyn” właściciel sklepu musi zaakceptować aktualną umowę powierzenia przetwarzania danych osobowych.
                </p>
            @endif

            @if (! $writeDecision->allowed && $writeDecision->reason !== 'dpa_required')
                <p class="shop-dpa-meta">{{ $writeDecision->message }}</p>
            @endif
        </div>

        <x-filament::section :heading="$dpa['title']">
            <p class="shop-dpa-meta">Wersja {{ $dpa['version'] }}</p>
            @if ($dpa['summary'] !== '')
                <p class="mt-2 font-medium">{{ $dpa['summary'] }}</p>
            @endif

            <div class="mt-4 shop-dpa-body">{{ $dpa['body'] }}</div>

            @if ($acceptance === null)
                @if ($isOwner)
                    <form method="POST" action="{{ route('shop.dpa.accept', $shop) }}" class="shop-dpa-form">
                        @csrf
                        <input type="hidden" name="version" value="{{ $dpa['version'] }}">

                        <label class="shop-dpa-check" for="dpa-accepted">
                            <input
                                id="dpa-accepted"
                                type="checkbox"
                                name="accepted"
                                value="1"
                                required
                                @error('accepted') aria-invalid="true" aria-describedby="dpa-accepted-error" @enderror
                            >
                            <span>
                                Zapoznałem(-am) się z treścią umowy powierzenia przetwarzania danych (wersja {{ $dpa['version'] }}) i akceptuję ją w imieniu sklepu {{ $shop->name }}.
                            </span>
                        </label>

                        @error('accepted')
                            <p id="dpa-accepted-error" class="shop-dpa-error" role="alert">{{ $message }}</p>
                        @enderror
                        @error('version')
                            <p class="shop-dpa-error" role="alert">{{ $message }}</p>
                        @enderror

                        <button type="submit" class="shop-dpa-button">
                            Akceptuję umowę powierzenia RODO
                        </button>
                    </form>
                @else
                    <p class="mt-6 shop-dpa-meta">
                        Akceptacji umowy powierzenia może dokonać wyłącznie właściciel sklepu.
                    </p>
                @endif
            @endif
        </x-filament::section>

        @if ($history->isNotEmpty())
            <x-filament::section heading="Historia akceptacji">
                <table class="shop-dpa-table" aria-label="Historia akceptacji umowy powierzenia RODO">
                    <thead>
                        <tr>
                            <th scope="col">Wersja</th>
                            <th scope="col">Data akceptacji</th>
                            <th scope="col">Zaakceptował</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $row)
                            <tr>
                                <th scope="row">{{ $row->version }}</th>
                                <td>{{ $row->accepted_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</td>
                                <td>{{ $row->acceptedBy ? $row->acceptedBy->name.' ('.$row->acceptedBy->email.')' : 'brak danych' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
