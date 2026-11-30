@php
    $stepperItems = [
        [1, 'Zbiornik', null],
        [2, 'Ryby i bezkręgowce', 'fauna'],
        [3, 'Rośliny', 'flora'],
        [4, 'Sprzęt i dekoracje', 'equipment'],
        [5, 'Pielęgnacja', 'care'],
        [6, 'Lista zakupów', null],
    ];
@endphp

<nav class="creator-stepper" aria-label="Kroki kreatora akwarium">
    <select aria-label="Przejdź do kroku" class="creator-step-select" :value="step" @change="goToStep($event.target.value)">
        @foreach ($stepperItems as [$num, $label])
            <option value="{{ $num }}">{{ $num }}. {{ $label }}</option>
        @endforeach
    </select>
    <ol class="creator-stepper-list">
        @foreach ($stepperItems as [$num, $label, $area])
            <li class="creator-stepper-item">
                <button
                    type="button"
                    class="creator-step-btn"
                    :aria-current="step === {{ $num }} ? 'step' : false"
                    @click="goToStep({{ $num }})"
                >
                    <span class="creator-step-num tabular-nums" aria-hidden="true">{{ $num }}</span>
                    <span>{{ $label }}</span>
                    @if ($area !== null)
                        <span
                            class="creator-step-badge tabular-nums"
                            x-show="selectedCountForArea('{{ $area }}') > 0"
                            x-cloak
                            x-text="selectedCountForArea('{{ $area }}')"
                            aria-hidden="true"
                        ></span>
                    @endif
                </button>
            </li>
        @endforeach
    </ol>
    <button type="button" class="creator-pill" @click="clearConfirmOpen = !clearConfirmOpen" :aria-expanded="clearConfirmOpen">
        Wyczyść szkic
    </button>
</nav>
