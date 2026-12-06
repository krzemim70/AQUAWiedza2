@php
    $money = static fn (int $grosze): string => number_format($grosze / 100, 2, ',', ' ').' zł';
@endphp

@if ($offers === [])
    <p class="text-sm text-gray-500 dark:text-gray-400">Brak ofert podpiętych do tej kampanii.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead>
                <tr class="border-b border-gray-200 text-xs text-gray-600 dark:border-gray-700 dark:text-gray-300">
                    <th class="px-3 py-2">Pozycja</th>
                    <th class="px-3 py-2">Sklep i miasto</th>
                    <th class="px-3 py-2">Cena promocyjna</th>
                    <th class="px-3 py-2">Cena regularna</th>
                    <th class="px-3 py-2">Okno promocji</th>
                    <th class="px-3 py-2">Widoczność na /promocje</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($offers as $row)
                    <tr class="border-b border-gray-100 align-top dark:border-gray-800">
                        <td class="px-3 py-2">
                            <div class="font-medium text-gray-900 dark:text-gray-100">{{ $row['record_name'] }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $row['area']->label() }}
                                @if ($row['variant'] !== '') · {{ $row['variant'] }} @endif
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            <div class="text-gray-900 dark:text-gray-100">{{ $row['shop_name'] }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $row['location_name'] }} ({{ $row['location_city'] }})</div>
                        </td>
                        <td class="px-3 py-2 font-semibold whitespace-nowrap text-gray-900 dark:text-gray-100">
                            {{ $money($row['promo_price_grosze']) }}
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap text-gray-600 dark:text-gray-300">
                            {{ $money($row['price_grosze']) }}
                        </td>
                        <td class="px-3 py-2 text-xs whitespace-nowrap text-gray-600 dark:text-gray-300">
                            @if ($row['promo_from'] !== null && $row['promo_to'] !== null)
                                {{ \Illuminate\Support\Carbon::instance($row['promo_from'])->timezone($displayTimezone)->format('d.m.Y H:i') }}
                                do
                                {{ \Illuminate\Support\Carbon::instance($row['promo_to'])->timezone($displayTimezone)->format('d.m.Y H:i') }}
                            @else
                                brak danych
                            @endif
                        </td>
                        <td class="px-3 py-2 text-xs">
                            @if ($row['publicly_visible'])
                                <span class="inline-flex items-center rounded-full bg-emerald-50 px-2.5 py-0.5 font-medium text-emerald-700 dark:bg-emerald-950/60 dark:text-emerald-300">
                                    Widoczna
                                </span>
                            @elseif (! $row['has_price_history'])
                                <span class="inline-flex items-center rounded-full bg-amber-50 px-2.5 py-0.5 font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300">
                                    Brak historii cen
                                </span>
                            @else
                                <span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-0.5 font-medium text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                                    Niewidoczna ({{ $row['state']->label() }}, stan: {{ $row['free_qty'] }})
                                </span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
