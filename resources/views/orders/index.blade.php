@extends('layouts.public')

@section('title', 'Moje zamówienia | Aikwarium')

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
        Moje zamówienia
        @if (($totalUnreadMessages ?? 0) > 0)
            <span class="order-unread-badge" aria-label="Nieprzeczytane wiadomości: {{ $totalUnreadMessages }}">Nieprzeczytane wiadomości: {{ $totalUnreadMessages }}</span>
        @endif
    </h1>

    @if (session('status'))
        <x-alert role="status" aria-live="polite">{{ session('status') }}</x-alert>
    @endif

    @if ($orders->isEmpty())
        <x-empty-state>
            <h2>Nie masz jeszcze zamówień</h2>
            <p>Po pierwszym zakupie zobaczysz tu status i historię realizacji zamówienia.</p>
            <x-button :href="route('cart.show')">Przejdź do koszyka</x-button>
        </x-empty-state>
    @else
        <div class="table-scroll">
            <table>
                <caption class="sr-only">Lista Twoich zamówień</caption>
                <thead>
                    <tr>
                        <th scope="col">Data</th>
                        <th scope="col">Sklep</th>
                        <th scope="col">Status</th>
                        <th scope="col">Płatność</th>
                        <th scope="col">Numer</th>
                        <th scope="col">Wiadomości</th>
                        <th scope="col" class="text-right">Suma</th>
                        <th scope="col"><span class="sr-only">Akcje</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($orders as $order)
                        <tr>
                            <td class="tabular-nums">
                                <time datetime="{{ $order->created_at->toIso8601String() }}">{{ $order->created_at->timezone($tz)->format('d.m.Y H:i') }}</time>
                            </td>
                            <td>{{ $order->shop->name }}</td>
                            <td>
                                {{ $order->state->label() }}
                                @if ($order->state === \App\Domain\Shops\Models\OrderState::AwaitingCustomer && $order->customer_due_at)
                                    <br><small>Decyzja do <time datetime="{{ $order->customer_due_at->toIso8601String() }}">{{ $order->customer_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></small>
                                @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Ready && $order->pickup_due_at)
                                    <br><small>Odbiór do <time datetime="{{ $order->pickup_due_at->toIso8601String() }}">{{ $order->pickup_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></small>
                                @elseif ($order->state === \App\Domain\Shops\Models\OrderState::New && $order->decision_due_at)
                                    <br><small>Decyzja sklepu do <time datetime="{{ $order->decision_due_at->toIso8601String() }}">{{ $order->decision_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</time></small>
                                @endif
                            </td>
                            <td>
                                {{ $order->payment_mode->label() }}
                                <br><small>{{ $order->fulfilment_method->label() }}</small>
                            </td>
                            <td class="tabular-nums">{{ $order->ean13 ?? 'brak danych' }}</td>
                            <td>
                                @php $unread = $unreadByOrder[$order->id] ?? 0; @endphp
                                @if ($unread > 0)
                                    <span class="order-unread-badge tabular-nums">{{ $unreadLabel($unread) }}</span>
                                @else
                                    brak
                                @endif
                            </td>
                            <td class="text-right tabular-nums">{{ $money($order->total_grosze) }}</td>
                            <td><a href="{{ route('orders.show', $order->id) }}" class="inline-flex min-h-11 items-center">Zobacz zamówienie</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
