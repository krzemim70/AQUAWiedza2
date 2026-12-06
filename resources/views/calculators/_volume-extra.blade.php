@if ($result)
    @if ($result->details['net'] !== null)
        <p class="tabular-nums"><strong class="font-semibold">Po odjęciu: {{ \App\Domain\Aquarium\Data\CalculatorResult::fmt($result->details['net'], 2) }}&nbsp;l</strong></p>
    @endif
    <p>Pasmo „{{ $result->details['band']->label() }}”. Do wyznaczenia pasma zaokrąglamy litraż w dół do pełnych litrów ({{ $result->details['band_liters'] }}&nbsp;l), bez wcześniejszego zaokrąglania do dwóch miejsc po przecinku.</p>
    @if ($saved)
        <x-alert type="success" role="status">Zapisano litraż {{ $saved }} w zbiorniku.</x-alert>
    @endif
    @auth
        @if ($tanks !== [])
            <form method="POST" action="{{ route('calculators.volume.save') }}">
                @csrf
                @foreach (['shape', 'length', 'width', 'diameter', 'height', 'deduct'] as $field)
                    <input type="hidden" name="{{ $field }}" value="{{ $in[$field] ?? '' }}">
                @endforeach
                <x-calc-field as="select" name="tank" label="Zapisz litraż w zbiorniku">
                    @foreach ($tanks as $id => $name)
                        <option value="{{ $id }}">{{ $name }}</option>
                    @endforeach
                </x-calc-field>
                <x-button type="submit" variant="secondary">Zapisz {{ round($result->details['save']) }}&nbsp;l w zbiorniku</x-button>
            </form>
        @endif
    @endauth
@endif
