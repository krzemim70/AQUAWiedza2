@push('styles')
    <style>
        .api-wrap {
            color: var(--color-ink, #14201f);
            display: grid;
            gap: 1.5rem;
            min-width: 0;
        }
        .api-card {
            background: #fff;
            border: 1px solid var(--color-line, #e3e9e7);
            border-radius: 1rem;
            display: grid;
            gap: 1rem;
            min-width: 0;
            padding: 1.25rem 1.5rem;
        }
        .api-meta {
            color: var(--color-muted, #566360);
            font-size: .9rem;
        }
        .api-field {
            display: grid;
            gap: .35rem;
            min-width: 0;
        }
        .api-field label {
            font-size: .875rem;
            font-weight: 600;
        }
        .api-input {
            background: #fff;
            border: 1px solid #cfd8d5;
            border-radius: .65rem;
            min-height: 2.75rem;
            padding: .5rem .75rem;
            width: 100%;
        }
        .api-checks {
            display: grid;
            gap: .5rem;
        }
        .api-check {
            align-items: flex-start;
            cursor: pointer;
            display: flex;
            gap: .65rem;
            min-height: 2.75rem;
            padding: .35rem 0;
        }
        .api-check input {
            flex: none;
            height: 1.25rem;
            margin-top: .15rem;
            width: 1.25rem;
        }
        .api-actions {
            display: flex;
            flex-wrap: wrap;
            gap: .75rem;
            align-items: center;
        }
        .api-btn {
            align-items: center;
            background: #14201f;
            border: 1px solid transparent;
            border-radius: 999px;
            color: #fff;
            cursor: pointer;
            display: inline-flex;
            font-weight: 600;
            gap: .4rem;
            justify-content: center;
            min-height: 2.75rem;
            padding: .5rem 1.2rem;
            text-decoration: none;
        }
        .api-btn-secondary {
            background: #fff;
            border-color: #566360;
            color: #14201f;
        }
        .api-btn-danger {
            background: #fff;
            border-color: #943432;
            color: #943432;
        }
        .api-alert {
            border: 1px solid #cfd8d5;
            border-radius: .75rem;
            display: grid;
            gap: .5rem;
            padding: .9rem 1rem;
        }
        .api-alert--error {
            background: #fef2f2;
            border-color: #943432;
            color: #943432;
        }
        .api-alert--warn {
            background: #fffbeb;
            border-color: #b45309;
            color: #78350f;
        }
        .api-alert--secret {
            background: #f3f8f6;
            border-color: #176b68;
        }
        .api-code {
            background: #f8faf9;
            border: 1px solid #d7e0dd;
            border-radius: .5rem;
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: .85rem;
            overflow-x: auto;
            padding: .75rem;
        }
        .api-table-wrap {
            overflow-x: auto;
        }
        .api-table {
            border-collapse: collapse;
            width: 100%;
        }
        .api-table th,
        .api-table td {
            border-bottom: 1px solid #e3e9e7;
            padding: .65rem .5rem;
            text-align: left;
            vertical-align: top;
        }
        .api-badge {
            border: 1px solid #cfd8d5;
            border-radius: 999px;
            display: inline-block;
            font-size: .78rem;
            font-weight: 600;
            padding: .15rem .6rem;
        }
        .api-badge--ok {
            background: #ecfdf5;
            border-color: #059669;
            color: #065f46;
        }
        .api-badge--warn {
            background: #fffbeb;
            border-color: #d97706;
            color: #92400e;
        }
        .api-badge--danger {
            background: #fef2f2;
            border-color: #dc2626;
            color: #991b1b;
        }
        .api-wrap :focus-visible {
            outline: 3px solid #2f8f88;
            outline-offset: 2px;
        }
    </style>
@endpush

<x-filament-panels::page>
    <div class="api-wrap">
        @if ($endpoint !== null && ! $endpoint->active && $endpoint->disabled_at !== null)
            <div class="api-alert api-alert--warn" role="status" aria-live="polite">
                <strong>Wyłącznik awaryjny webhooka jest aktywny.</strong>
                <span>
                    Endpoint {{ $endpoint->url }} został wyłączony {{ $endpoint->disabled_at->copy()->timezone($tz)->format('d.m.Y H:i') }}.
                    Powód: {{ $endpoint->disabled_reason ?? 'przekroczono limit błędów dostarczenia' }}.
                </span>
                <span class="api-meta">
                    Po naprawieniu serwera sklepu zaznacz „Endpoint aktywny”, zapisz konfigurację i pobierz pominięte zamówienia przez <code>GET /api/v1/shop/orders?updated_since=...</code>.
                </span>
            </div>
        @endif

        <section class="api-card" aria-labelledby="api-tokens-heading">
            <div>
                <h2 id="api-tokens-heading" class="text-lg font-semibold">Tokeny dostępowe API sklepu</h2>
                <p class="api-meta">
                    Token jest przypięty bezpośrednio do sklepu {{ $shop->name }} (nie do konta pracownika). Limit aktywnych tokenów: {{ $maxTokens }}.
                </p>
            </div>

            <div aria-live="polite" aria-atomic="true">
                @if ($tokenError !== null)
                    <div class="api-alert api-alert--error" role="alert">{{ $tokenError }}</div>
                @endif

                @if ($newlyCreatedToken !== null)
                    <div class="api-alert api-alert--secret" role="status">
                        <strong>Nowy token API (wyświetlany jednorazowo):</strong>
                        <p class="api-meta">Zapisz ten token w bezpiecznym miejscu w systemie sklepu. Po odświeżeniu strony nie będzie można go odczytać ponownie.</p>
                        <div class="api-actions">
                            <label for="new-api-token-value" class="sr-only">Wartość nowego tokenu API</label>
                            <input
                                id="new-api-token-value"
                                type="text"
                                readonly
                                value="{{ $newlyCreatedToken }}"
                                class="api-input font-mono text-sm"
                            >
                            <button
                                type="button"
                                class="api-btn api-btn-secondary"
                                onclick="navigator.clipboard?.writeText(document.getElementById('new-api-token-value').value)"
                            >
                                Kopiuj token
                            </button>
                        </div>
                    </div>
                @endif
            </div>

            <form wire:submit="createToken" class="grid gap-4">
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="api-field">
                        <label for="token-name">Nazwa tokenu (np. Kolektor magazyn Mokotów)</label>
                        <input
                            id="token-name"
                            type="text"
                            wire:model="tokenName"
                            class="api-input"
                            maxlength="100"
                            required
                            placeholder="Kolektor stanów magazynowych"
                        >
                    </div>
                    <div class="api-field">
                        <label for="token-expires">Data wygaśnięcia (opcjonalnie)</label>
                        <input
                            id="token-expires"
                            type="date"
                            wire:model="tokenExpiresAt"
                            class="api-input"
                        >
                    </div>
                </div>

                <fieldset class="grid gap-2">
                    <legend class="text-sm font-semibold">Zakresy uprawnień (zasada najmniejszych uprawnień)</legend>
                    <div class="api-checks">
                        @foreach ($abilityCases as $ability)
                            <label class="api-check" for="ability-{{ $ability->value }}">
                                <input
                                    id="ability-{{ $ability->value }}"
                                    type="checkbox"
                                    value="{{ $ability->value }}"
                                    wire:model="tokenAbilities"
                                >
                                <span>
                                    <strong>{{ $ability->label() }}</strong>
                                    <span class="block api-meta">{{ $ability->description() }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div class="api-actions">
                    <button type="submit" class="api-btn">Utwórz token API</button>
                    @if ($tokens->isNotEmpty())
                        <button
                            type="button"
                            class="api-btn api-btn-danger"
                            wire:click="revokeAllTokens"
                            wire:confirm="Czy na pewno chcesz unieważnić wszystkie tokeny API sklepu?"
                        >
                            Unieważnij wszystkie tokeny
                        </button>
                    @endif
                </div>
            </form>

            @if ($tokens->isEmpty())
                <p class="api-meta">Brak utworzonych tokenów API dla tego sklepu.</p>
            @else
                <div class="api-table-wrap">
                    <table class="api-table" aria-label="Lista tokenów API sklepu">
                        <thead>
                            <tr>
                                <th scope="col">Nazwa</th>
                                <th scope="col">Zakresy</th>
                                <th scope="col">Ostatnie użycie</th>
                                <th scope="col">Ważny do</th>
                                <th scope="col">Akcja</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tokens as $token)
                                <tr wire:key="shop-token-{{ $token->id }}">
                                    <td>
                                        <strong>{{ $token->name }}</strong>
                                        <div class="api-meta">ID #{{ $token->id }} · utworzono {{ $token->created_at?->copy()->timezone($tz)->format('d.m.Y H:i') }}</div>
                                    </td>
                                    <td>
                                        @foreach ((array) $token->abilities as $scope)
                                            <span class="api-badge">{{ $scope }}</span>
                                        @endforeach
                                    </td>
                                    <td>{{ $token->last_used_at ? $token->last_used_at->copy()->timezone($tz)->format('d.m.Y H:i') : 'Nigdy' }}</td>
                                    <td>{{ $token->expires_at ? $token->expires_at->copy()->timezone($tz)->format('d.m.Y H:i') : 'Bezterminowo' }}</td>
                                    <td>
                                        <button
                                            type="button"
                                            class="api-btn api-btn-danger"
                                            wire:click="revokeToken({{ $token->id }})"
                                            wire:confirm="Unieważnić token „{{ $token->name }}”?"
                                        >
                                            Unieważnij
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <section class="api-card" aria-labelledby="api-webhooks-heading">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 id="api-webhooks-heading" class="text-lg font-semibold">Webhooki wychodzące (HMAC-SHA256)</h2>
                    <p class="api-meta">
                        Powiadomienia o zamówieniach i statusie „Na stanie” bez danych osobowych kupujących w ładunku (RODO).
                    </p>
                </div>
                @if ($endpoint !== null)
                    <span class="api-badge {{ $endpoint->active ? 'api-badge--ok' : 'api-badge--danger' }}">
                        {{ $endpoint->active ? 'Aktywny' : 'Wyłączony' }}
                    </span>
                @endif
            </div>

            <div aria-live="polite" aria-atomic="true">
                @if ($webhookError !== null)
                    <div class="api-alert api-alert--error" role="alert">{{ $webhookError }}</div>
                @endif

                @if ($pingStatusMessage !== null)
                    <div class="api-alert api-alert--secret" role="status">{{ $pingStatusMessage }}</div>
                @endif

                @if ($newlyCreatedWebhookSecret !== null)
                    <div class="api-alert api-alert--secret" role="status">
                        <strong>Sekret podpisu HMAC-SHA256 (wyświetlany jednorazowo):</strong>
                        <p class="api-meta">Użyj tego sekretu do weryfikacji nagłówka <code>X-Aikwarium-Signature</code>.</p>
                        <div class="api-actions">
                            <label for="new-webhook-secret-value" class="sr-only">Sekret podpisu HMAC</label>
                            <input
                                id="new-webhook-secret-value"
                                type="text"
                                readonly
                                value="{{ $newlyCreatedWebhookSecret }}"
                                class="api-input font-mono text-sm"
                            >
                            <button
                                type="button"
                                class="api-btn api-btn-secondary"
                                onclick="navigator.clipboard?.writeText(document.getElementById('new-webhook-secret-value').value)"
                            >
                                Kopiuj sekret
                            </button>
                        </div>
                    </div>
                @endif
            </div>

            <form wire:submit="saveWebhook" class="grid gap-4">
                <div class="api-field">
                    <label for="webhook-url">Adres HTTPS odbiorcy webhooków (port 443, publiczny adres)</label>
                    <input
                        id="webhook-url"
                        type="url"
                        wire:model="webhookUrl"
                        class="api-input"
                        maxlength="512"
                        required
                        placeholder="https://erp.twoj-sklep.pl/webhooks/aikwarium"
                    >
                </div>

                <fieldset class="grid gap-2">
                    <legend class="text-sm font-semibold">Subskrybowane zdarzenia</legend>
                    <div class="api-checks">
                        @foreach ($eventCases as $event)
                            <label class="api-check" for="event-{{ $event->value }}">
                                <input
                                    id="event-{{ $event->value }}"
                                    type="checkbox"
                                    value="{{ $event->value }}"
                                    wire:model="webhookEvents"
                                >
                                <span>{{ $event->label() }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <label class="api-check" for="webhook-active">
                    <input id="webhook-active" type="checkbox" wire:model="webhookActive">
                    <span>Endpoint aktywny (odznaczenie wstrzymuje wysyłkę; ponowne zaznaczenie resetuje licznik błędów)</span>
                </label>

                <div class="api-actions">
                    <button type="submit" class="api-btn">Zapisz konfigurację webhooka</button>
                    @if ($endpoint !== null)
                        <button type="button" class="api-btn api-btn-secondary" wire:click="sendWebhookPing">
                            Wyślij testowy ping
                        </button>
                        <button
                            type="button"
                            class="api-btn api-btn-secondary"
                            wire:click="rotateWebhookSecret"
                            wire:confirm="Wygenerować nowy sekret HMAC? Poprzedni będzie działał równolegle przez okres przejściowy."
                        >
                            Obróć sekret HMAC
                        </button>
                    @endif
                </div>
            </form>

            @if ($deliveries->isNotEmpty())
                <div class="grid gap-2">
                    <h3 class="text-base font-semibold">Ostatnie dostarczenia webhooków</h3>
                    <div class="api-table-wrap">
                        <table class="api-table" aria-label="Historia ostatnich dostarczeń webhooków">
                            <thead>
                                <tr>
                                    <th scope="col">ID przesyłki</th>
                                    <th scope="col">Zdarzenie</th>
                                    <th scope="col">Status</th>
                                    <th scope="col">Próby / HTTP</th>
                                    <th scope="col">Czas</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($deliveries as $delivery)
                                    <tr wire:key="wh-del-{{ $delivery->id }}">
                                        <td class="font-mono text-xs">{{ $delivery->public_id }}</td>
                                        <td>{{ $delivery->event_type }}</td>
                                        <td>
                                            <span class="api-badge {{ $delivery->state === 'delivered' ? 'api-badge--ok' : ($delivery->state === 'pending' ? 'api-badge--warn' : 'api-badge--danger') }}">
                                                {{ $delivery->state }}
                                            </span>
                                            @if ($delivery->last_error !== null)
                                                <div class="api-meta">{{ $delivery->last_error }}</div>
                                            @endif
                                        </td>
                                        <td>{{ $delivery->attempts }} · {{ $delivery->last_http_status ?? 'brak danych' }}</td>
                                        <td>{{ $delivery->created_at->copy()->timezone($tz)->format('d.m.Y H:i:s') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </section>

        <section class="api-card" aria-labelledby="api-docs-heading">
            <h2 id="api-docs-heading" class="text-lg font-semibold">Szybki przewodnik integracji</h2>
            <p class="api-meta">
                Adres bazowy: <code>{{ $apiBaseUrl }}</code> · Próg świeżości dla statusu „Na stanie”: <strong>{{ $freshnessMinutes }} min</strong> (zalecany interwał synchronizacji: co 3-5 min).
            </p>
            <div class="grid gap-2 text-sm">
                <p><strong>1. Uwierzytelnienie:</strong> nagłówek <code>Authorization: Bearer &lt;token&gt;</code> oraz <code>Accept: application/json</code>.</p>
                <p><strong>2. Idempotencja mutacji POST:</strong> obowiązkowy nagłówek <code>Idempotency-Key</code> (8-64 drukowalne znaki ASCII, zalecany UUIDv4).</p>
                <p><strong>3. Podpis webhooków:</strong> weryfikuj nagłówek <code>X-Aikwarium-Signature: t=&lt;unix&gt;,v1=&lt;hex&gt;</code> funkcją <code>hash_hmac('sha256', "{$t}.{$rawBody}", $secret)</code> w stałym czasie (<code>hash_equals</code>).</p>
            </div>
            <pre class="api-code"><code>POST {{ $apiBaseUrl }}/stock/batch
Authorization: Bearer &lt;token&gt;
Content-Type: application/json
Idempotency-Key: 550e8400-e29b-41d4-a716-446655440000

{
  "quantity_mode": "physical_minus_reserved",
  "source_captured_at": "2026-12-01T11:40:05Z",
  "items": [
    { "location_id": 1, "external_sku": "SKU-001", "physical_qty": 12, "price_grosze": 1990 }
  ]
}</code></pre>
        </section>
    </div>
</x-filament-panels::page>
