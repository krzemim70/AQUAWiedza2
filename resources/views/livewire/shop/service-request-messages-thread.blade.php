<div class="space-y-4">
    @if ($statusMessage !== '')
        <p role="status" aria-live="polite" class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
            {{ $statusMessage }}
        </p>
    @endif

    @if ($serviceRequest->isGuest())
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Zgłoszenie wysłał gość bez konta. Wątek wiadomości w serwisie jest dostępny wyłącznie dla zalogowanych klientów; skontaktuj się bezpośrednio na podany adres e-mail lub numer telefonu.
        </p>
    @else
        <div role="log" aria-live="polite" aria-relevant="additions text" class="space-y-3">
            @if ($serviceRequest->messages->isEmpty())
                <p class="text-sm text-gray-600 dark:text-gray-400">Brak wiadomości w tym zgłoszeniu.</p>
            @else
                <ol class="space-y-3">
                    @foreach ($serviceRequest->messages as $message)
                        @php
                            $authorLabel = match ($message->author_role) {
                                \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::Customer => $serviceRequest->contactVisible() && $serviceRequest->contact !== null
                                    ? 'Klient ('.$serviceRequest->contact->name.')'
                                    : 'Klient',
                                \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::Shop => 'Usługodawca',
                                \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::System => 'System',
                            };
                            $isShop = $message->author_role === \App\Domain\Shops\Services\Models\ServiceRequestMessageAuthor::Shop;
                        @endphp
                        <li class="rounded-lg border px-4 py-3 {{ $isShop ? 'border-teal-200 bg-teal-50/60 dark:border-teal-800 dark:bg-teal-950/30' : 'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900' }}">
                            <p class="mb-1 text-xs text-gray-600 dark:text-gray-400">
                                <strong class="font-semibold text-gray-900 dark:text-gray-100">{{ $authorLabel }}</strong>
                                · <time datetime="{{ $message->created_at->toIso8601String() }}">{{ $message->created_at->timezone($tz)->format('d.m.Y H:i') }}</time>
                                @if ($isShop)
                                    · <span>{{ $message->read_at !== null ? 'Przeczytano przez klienta' : 'Nieprzeczytano' }}</span>
                                @endif
                            </p>
                            @if ($message->bodyVisible($serviceRequest))
                                <p class="whitespace-pre-line break-words text-sm text-gray-900 dark:text-gray-100">{{ $message->body }}</p>
                            @else
                                <p class="text-sm italic text-gray-500 dark:text-gray-400">Treść wiadomości usunięta po okresie przechowywania.</p>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>

        @if ($canSend)
            <form wire:submit="send" class="space-y-3 pt-2">
                <div>
                    <label for="shop-service-request-message-body-{{ $serviceRequest->id }}" class="mb-1 block text-sm font-medium text-gray-900 dark:text-gray-100">
                        Napisz wiadomość do klienta
                    </label>
                    <textarea
                        id="shop-service-request-message-body-{{ $serviceRequest->id }}"
                        wire:model="body"
                        rows="3"
                        maxlength="{{ $maxLength }}"
                        required
                        aria-describedby="shop-service-request-message-help-{{ $serviceRequest->id }}{{ $errors->has('body') ? ' shop-service-request-message-error-'.$serviceRequest->id : '' }}"
                        @error('body') aria-invalid="true" @enderror
                        class="block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-xs focus:border-teal-600 focus:outline-hidden focus:ring-2 focus:ring-teal-500/30 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                    ></textarea>
                    <p id="shop-service-request-message-help-{{ $serviceRequest->id }}" class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                        Maksymalnie {{ $maxLength }} znaków. Linki wyświetlają się jako zwykły tekst.
                    </p>
                    @error('body')
                        <p id="shop-service-request-message-error-{{ $serviceRequest->id }}" role="alert" class="mt-1 text-xs font-medium text-red-700 dark:text-red-400">
                            {{ $message }}
                        </p>
                    @enderror
                </div>
                <div>
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        class="inline-flex min-h-11 items-center justify-center rounded-lg bg-teal-700 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600 disabled:opacity-60"
                    >
                        Wyślij wiadomość
                    </button>
                </div>
            </form>
        @else
            <p class="text-sm text-gray-600 dark:text-gray-400">
                {{ $sendReason ?? 'Wysyłanie nowych wiadomości jest zablokowane. Wątek jest dostępny wyłącznie do odczytu.' }}
            </p>
        @endif
    @endif
</div>
