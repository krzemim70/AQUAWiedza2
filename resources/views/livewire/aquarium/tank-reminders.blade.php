<div class="space-y-6">
    <div aria-live="polite" aria-atomic="true">
        @if ($consentStatus !== null)
            <x-alert type="success" role="status">{{ $consentStatus }}</x-alert>
        @endif
    </div>

    @if ($askEmailConsent)
        <aside
            class="rounded-md border border-line bg-surface p-4 space-y-3"
            role="region"
            aria-labelledby="reminder-email-consent-heading"
            data-notification-consent-card="reminders"
        >
            <p id="reminder-email-consent-heading" class="!mb-0 font-medium">
                {{ \App\Domain\Notifications\Topic::Reminders->consentQuestion() }}
            </p>
            <p class="!mb-0 text-sm text-muted">
                Możesz to później zmienić w ustawieniach powiadomień w Moim koncie.
            </p>
            <div class="flex flex-wrap gap-3">
                <x-button type="button" class="min-h-11" wire:click="respondEmailConsent(true)">Tak, wysyłaj e-maile</x-button>
                <x-button type="button" variant="secondary" class="min-h-11" wire:click="respondEmailConsent(false)">Nie, dziękuję</x-button>
            </div>
        </aside>
    @endif

    <div>
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 class="!mb-0">Najbliższe przypomnienia</h3>
            <p class="!mb-0 text-sm text-muted tabular-nums">
                @if ($reminderLimit === null)
                    Aktywne przypomnienia na koncie: {{ $activeCount }} (bez limitu w planie Pro)
                @else
                    Aktywne przypomnienia na koncie: {{ $activeCount }} / {{ $reminderLimit }}
                @endif
            </p>
        </div>
        @error('form')
            <x-alert type="error" role="alert">{{ $message }}</x-alert>
        @enderror
        @forelse ($occurrences as $occurrence)
            @php $isReadOnly = in_array($occurrence->reminder_id, $readOnlyReminderIds, true); @endphp
            <article wire:key="occ-{{ $occurrence->id }}">
                <p>
                    <time datetime="{{ $occurrence->due_on->toDateString() }}">{{ $occurrence->due_on->format('d.m.Y') }}</time>: {{ $occurrence->reminder->title() }}
                    @if ($occurrence->reminder->interval_days)
                        (co {{ $occurrence->reminder->interval_days }} {{ $occurrence->reminder->interval_days === 1 ? 'dzień' : 'dni' }})
                    @endif
                    @if ($occurrence->due_on->toDateString() < $today)
                        <strong>zaległe</strong>
                    @endif
                    @if ($isReadOnly)
                        <span class="ml-2 inline-block rounded border border-line bg-tint px-2 py-0.5 text-xs font-medium text-muted">Tylko do odczytu</span>
                    @endif
                </p>
                @if ($isReadOnly)
                    <p class="text-sm text-muted">{{ $tankReadOnly ? $tankReadOnlyMessage : $reminderReadOnlyMessage }}</p>
                @endif
                <div class="mt-3 flex flex-wrap gap-3">
                    @unless ($isReadOnly)
                        <x-button type="button" variant="secondary" wire:click="complete({{ $occurrence->id }})" wire:loading.attr="disabled" wire:target="complete({{ $occurrence->id }})">
                            <span wire:loading.remove wire:target="complete({{ $occurrence->id }})">Oznacz jako wykonane</span>
                            <span wire:loading.inline wire:target="complete({{ $occurrence->id }})" aria-busy="true">Zapisywanie…</span>
                        </x-button>
                        <x-button type="button" variant="secondary" wire:click="edit({{ $occurrence->reminder_id }})">Edytuj przypomnienie</x-button>
                    @endunless
                    <x-button type="button" variant="secondary" wire:click="cancel({{ $occurrence->reminder_id }})" wire:confirm="Anulować to przypomnienie?">Anuluj przypomnienie</x-button>
                </div>
            </article>
        @empty
            <x-empty-state>
                <h4>Brak nadchodzących przypomnień</h4>
                <p>Dodaj pierwsze przypomnienie w formularzu poniżej, aby pilnować podmian wody i prac serwisowych.</p>
                <x-button variant="secondary" href="#reminder-form-heading">Przejdź do formularza przypomnienia</x-button>
            </x-empty-state>
        @endforelse
    </div>

    <div class="border-t border-line pt-6">
        <h3 id="reminder-form-heading">{{ $editingId === null ? 'Nowe przypomnienie' : 'Edycja przypomnienia' }}</h3>
        @if ($tankReadOnly)
            <x-alert type="info" role="status">{{ $tankReadOnlyMessage }}</x-alert>
        @elseif ($editingId === null && ! $canAdd)
            <x-alert type="info" role="status">
                <p class="!mt-0">{{ $addMessage }}</p>
                @if ($proTrial->canStart)
                    <form method="POST" action="{{ route('account.pro-trial.start') }}" class="mt-3 !mb-0">
                        @csrf
                        <x-button type="submit" class="min-h-11">
                            Wypróbuj Pro przez {{ $proTrial->trialDays }} dni bez karty
                        </x-button>
                    </form>
                @endif
            </x-alert>
        @else
            <form wire:submit="save" wire:loading.attr="aria-busy" wire:target="save">
                <x-field name="type" label="Rodzaj" as="select" required>
                    @foreach ($types as $kind)
                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                    @endforeach
                </x-field>
                <x-field name="label" label="Nazwa (opcjonalnie)" maxlength="100" />
                <x-field name="due_on" type="date" label="Najbliższy termin" required />
                <x-field name="interval_days" type="number" label="Powtarzaj co (dni, puste = jednorazowe)" min="1" />
                <div class="flex flex-wrap gap-3">
                    <x-button type="submit" wire:loading.attr="disabled" wire:target="save">
                        <span wire:loading.remove wire:target="save">{{ $editingId === null ? 'Dodaj przypomnienie' : 'Zapisz przypomnienie' }}</span>
                        <span wire:loading.inline wire:target="save" aria-busy="true">Zapisywanie…</span>
                    </x-button>
                    @if ($editingId !== null)
                        <x-button type="button" variant="secondary" wire:click="cancelEdit">Anuluj edycję</x-button>
                    @endif
                </div>
            </form>
        @endif
    </div>
</div>
