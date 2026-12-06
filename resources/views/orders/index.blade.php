@extends('layouts.public')

@section('title', 'Moje zamówienia | Aikwarium')

@section('content')
    @php($tz = config('app.display_timezone'))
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
        <x-empty-state>Nie masz jeszcze zamówień. Dodaj oferty do <a href="{{ route('cart.show') }}">koszyka</a>.</x-empty-state>
    @else
        <div class="table-scroll">
            <table>
                <thead>
                    <tr><th>Data</th><th>Sklep</th><th>Status</th><th>Płatność</th><th>Numer</th><th>Wiadomości</th><th>Suma</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($orders as $order)
                        <tr>
                            <td>{{ $order->created_at->timezone($tz)->format('d.m.Y H:i') }}</td>
                            <td>{{ $order->shop->name }}</td>
                            <td>
                                {{ $order->state->label() }}
                                @if ($order->state === \App\Domain\Shops\Models\OrderState::AwaitingCustomer && $order->customer_due_at)
                                    <br><small>Decyzja do {{ $order->customer_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</small>
                                @elseif ($order->state === \App\Domain\Shops\Models\OrderState::Ready && $order->pickup_due_at)
                                    <br><small>Odbiór do {{ $order->pickup_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</small>
                                @elseif ($order->state === \App\Domain\Shops\Models\OrderState::New && $order->decision_due_at)
                                    <br><small>Decyzja sklepu do {{ $order->decision_due_at->copy()->timezone($tz)->format('d.m.Y H:i') }}</small>
                                @endif
                            </td>
                            <td>
                                {{ $order->payment_mode->label() }}
                                <br><small>{{ $order->fulfilment_method->label() }}</small>
                            </td>
                            <td>{{ $order->ean13 ?? 'brak danych' }}</td>
                            <td>
                                @php($unread = $unreadByOrder[$order->id] ?? 0)
                                @if ($unread > 0)
                                    <span class="order-unread-badge">{{ $unread }} nowe</span>
                                @else
                                    brak
                                @endif
                            </td>
                            <td>{{ number_format($order->total_grosze / 100, 2, ',', ' ') }} zł</td>
                            <td><a href="{{ route('orders.show', $order->id) }}" class="inline-flex min-h-11 items-center">Szczegóły</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
