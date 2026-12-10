@php
    $tz = (string) config('app.display_timezone', 'Europe/Warsaw');
@endphp

@if ($proTrial->canStart || $proTrial->canCancel || ($proTrial->used && $tier === \App\Domain\IdentityAccess\Models\Tier::Tank))
    <section class="my-6 rounded-lg border border-line bg-tint p-5" aria-labelledby="pro-trial-heading">
        <h2 id="pro-trial-heading" class="!mt-0">Plan Pro bez karty</h2>

        @if ($proTrial->canStart)
            <p>
                Wypróbuj plan Pro przez {{ $proTrial->trialDays }} dni bez podawania karty płatniczej.
                Otrzymasz nielimitowane zbiorniki, pełną historię i trendy pomiarów, przypomnienia i zapasy bez limitu, podpowiedzi, dziennik oraz nielimitowane pytania Asystenta.
            </p>
            <p class="text-sm text-muted">
                Możesz zrezygnować jednym przyciskiem w dowolnym momencie. Po zakończeniu okresu próbnego Twoje dane zostaną na koncie (pozycje ponad limit Free przejdą w tryb tylko do odczytu).
            </p>
            <form method="POST" action="{{ route('account.pro-trial.start') }}" class="!m-0">
                @csrf
                <x-button type="submit" class="min-h-11">
                    Rozpocznij {{ $proTrial->trialDays }}-dniowy okres próbny Pro
                </x-button>
            </form>
        @elseif ($proTrial->canCancel)
            <p>
                Trwa Twój okres próbny planu Pro
                @if ($proTrial->endsAt !== null)
                    (do <time datetime="{{ \Illuminate\Support\Carbon::instance($proTrial->endsAt)->toIso8601String() }}">{{ \Illuminate\Support\Carbon::instance($proTrial->endsAt)->timezone($tz)->format('d.m.Y') }}</time>).
                @endif
            </p>
            <p class="text-sm text-muted">
                Rezygnacja kończy okres próbny od razu. Wszystkie zapisane dane zostają na koncie; pozycje ponad limit Free będą dostępne tylko do odczytu.
            </p>
            <form method="POST" action="{{ route('account.pro-trial.cancel') }}" class="!m-0">
                @csrf
                <x-button type="submit" variant="secondary" class="min-h-11">
                    Zrezygnuj z okresu próbnego Pro
                </x-button>
            </form>
        @else
            <p class="!mb-0 text-sm text-muted">
                Jednorazowy okres próbny planu Pro został już wykorzystany na tym koncie. Twoje zapisane dane pozostają bezpieczne; pozycje ponad limit planu Free są dostępne tylko do odczytu.
            </p>
        @endif
    </section>
@endif
