@php
    $report = $this->report();
    $tz = (string) config('app.display_timezone');
    $channelLabel = $report->channel?->label() ?? 'Wszystkie kanały (web i app)';
@endphp

<x-filament-panels::page>
    <div class="space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Okres zestawienia">
                @foreach ([7 => '7 dni', 30 => '30 dni', 90 => '90 dni'] as $optionDays => $optionLabel)
                    <x-filament::button
                        type="button"
                        size="sm"
                        class="min-h-11"
                        :color="$report->days === $optionDays ? 'primary' : 'gray'"
                        wire:click="setDays({{ $optionDays }})"
                    >
                        {{ $optionLabel }}
                    </x-filament::button>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Podział kanałów">
                @foreach (['all' => 'Wszystkie', 'web' => 'Strona (web)', 'app' => 'Aplikacja (app)'] as $optionChannel => $optionLabel)
                    <x-filament::button
                        type="button"
                        size="sm"
                        class="min-h-11"
                        :color="($report->channel?->value ?? 'all') === $optionChannel ? 'primary' : 'gray'"
                        wire:click="setChannel('{{ $optionChannel }}')"
                    >
                        {{ $optionLabel }}
                    </x-filament::button>
                @endforeach
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="text-sm text-gray-500 dark:text-gray-400">Zdarzenia w okresie ({{ $report->days }} dni)</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($report->totalEvents, 0, ',', "\u{00A0}") }}</div>
            </div>
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="text-sm text-gray-500 dark:text-gray-400">Strona (web)</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($report->webEvents, 0, ',', "\u{00A0}") }}</div>
            </div>
            <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div class="text-sm text-gray-500 dark:text-gray-400">Aplikacja (app)</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($report->appEvents, 0, ',', "\u{00A0}") }}</div>
            </div>
        </div>

        <div class="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
            <div class="border-b border-gray-200 px-4 py-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">
                Konwersja krok do kroku liczona dla: <span class="font-medium">{{ $channelLabel }}</span>
                (od {{ $report->since->timezone($tz)->format('Y-m-d H:i') }} do {{ $report->until->timezone($tz)->format('Y-m-d H:i') }}).
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-600 dark:border-white/10 dark:bg-white/5 dark:text-gray-300">
                        <tr>
                            <th scope="col" class="px-4 py-3">Krok</th>
                            <th scope="col" class="px-4 py-3 text-right">Sesje razem</th>
                            <th scope="col" class="px-4 py-3 text-right">Strona (web)</th>
                            <th scope="col" class="px-4 py-3 text-right">Aplikacja (app)</th>
                            <th scope="col" class="px-4 py-3 text-right">Konwersja krok do kroku</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($report->steps as $index => $step)
                            <tr>
                                <th scope="row" class="px-4 py-3 font-medium">
                                    <span class="mr-2 text-gray-400 tabular-nums">{{ $index + 1 }}.</span>{{ $step->event->label() }}
                                    <span class="ml-2 text-xs font-normal text-gray-400">{{ $step->event->value }}</span>
                                </th>
                                <td class="px-4 py-3 text-right font-medium tabular-nums">{{ number_format($step->totalSessions, 0, ',', "\u{00A0}") }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ number_format($step->webSessions, 0, ',', "\u{00A0}") }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ number_format($step->appSessions, 0, ',', "\u{00A0}") }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ $this->formatPercent($step->stepConversionPercent) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <p class="text-xs text-gray-500 dark:text-gray-400">
            Zestawienie obejmuje wyłącznie zdarzenia zapisane po wyrażeniu zgody na kategorię „Statystyki”. Liczby przedstawiają unikalne anonimowe sesje w wybranym okresie.
        </p>
    </div>
</x-filament-panels::page>
