@extends('layouts.public')

@section('title', 'Moje zgłoszenia usług | Aikwarium')

@section('content')
    @php
        $tz = config('app.display_timezone');
        $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', "\u{00A0}")."\u{00A0}zł";
        $unreadLabel = static function (int $count): string {
            if ($count === 1) {
                return '1 nowe';
            }
            $mod100 = $count % 100;
            $mod10 = $count % 10;

            return ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14))
                ? "{$count} nowe"
                : "{$count} nowych";
        };
    @endphp

    <h1>
        Moje zgłoszenia usług
        @if (($totalUnreadMessages ?? 0) > 0)
            <span class="order-unread-badge" aria-label="Nieprzeczytane wiadomości: {{ $totalUnreadMessages }}">Nieprzeczytane wiadomości: {{ $totalUnreadMessages }}</span>
        @endif
    </h1>

    @if (session('status'))
        <x-alert role="status" aria-live="polite">{{ session('status') }}</x-alert>
    @endif

    @if ($serviceRequests->isEmpty())
        <x-empty-state>
            <h2>Nie masz jeszcze zgłoszeń usług</h2>
            <p>Po wysłaniu pierwszego zapytania o usługę zobaczysz tu jego status, historię i wiadomości z firmą.</p>
            <x-button :href="route('account')">Wróć do mojego konta</x-button>
        </x-empty-state>
    @else
        <div class="table-scroll">
            <table>
                <caption class="sr-only">Lista Twoich zgłoszeń usług</caption>
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Numer</th>
                        <th scope="col">Usługa</th>
                        <th scope="col">Firma</th>
                        <th scope="col">Status</th>
                        <th scope="col">Cena orientacyjna</th>
                        <th scope="col">Wiadomości</th>
                        <th scope="col"><span class="sr-only">Akcje</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($serviceRequests as $req)
                        @php
                            $priceText = $req->price_to_grosze !== null && $req->price_to_grosze > $req->price_from_grosze
                                ? $money($req->price_from_grosze).' do '.$money($req->price_to_grosze).' / '.$req->price_unit->unitSuffix()
                                : 'od '.$money($req->price_from_grosze).' / '.$req->price_unit->unitSuffix();
                            $unread = $unreadByRequest[$req->id] ?? 0;
                        @endphp
                        <tr>
                            <td class="tabular-nums">
                                <time datetime="{{ $req->created_at->toIso8601String() }}">{{ $req->created_at->timezone($tz)->format('d.m.Y H:i') }}</time>
                            </td>
                            <td class="tabular-nums">{{ $req->public_id }}</td>
                            <td>{{ $req->service_title }}</td>
                            <td>{{ $req->shop->name }}</td>
                            <td>{{ $req->state->label() }}</td>
                            <td class="tabular-nums">{{ $priceText }}</td>
                            <td>
                                @if ($unread > 0)
                                    <span class="order-unread-badge tabular-nums">{{ $unreadLabel($unread) }}</span>
                                @else
                                    brak
                                @endif
                            </td>
                            <td>
                                <a href="{{ route('account.service-requests.show', $req->id) }}" class="inline-flex min-h-11 items-center">Zobacz zgłoszenie</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
