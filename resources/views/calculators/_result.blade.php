{{-- Obszar wyniku zawsze w DOM-ie (aria-live), żeby czytnik ogłosił zmianę. --}}
<div id="wynik" aria-live="polite" aria-atomic="true">
    @if ($result)
        <section class="result-card" aria-labelledby="wynik-naglowek">
            <h2 id="wynik-naglowek" class="tabular-nums">
                @if ($result->value === null)
                    {{ $missingHeadline ?? 'Brak danych' }}
                @else
                    {{ $headline ?? 'Wynik' }}: {{ \App\Domain\Aquarium\Data\CalculatorResult::fmt($result->value, $decimals ?? 2) }}&nbsp;{{ $result->unit }}
                @endif
            </h2>
            @isset($extra)
                @include($extra)
            @endisset
            @if ($result->steps !== [])
                <details open>
                    <summary>Jak policzono</summary>
                    <ol>
                        @foreach ($result->steps as $step)
                            <li>{{ $step }}</li>
                        @endforeach
                    </ol>
                </details>
            @endif
            @foreach ($result->notes as $note)
                <p><small>{{ $note }}</small></p>
            @endforeach
        </section>
    @endif
</div>
