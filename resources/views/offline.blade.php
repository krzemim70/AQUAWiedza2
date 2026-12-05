<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <meta name="theme-color" content="#176b68">
    <title>Połączenie niedostępne — Aikwarium</title>
    <style>
        :root { color: #14201f; background: #fafbfa; font-family: system-ui, -apple-system, sans-serif; font-size: 16px; }
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 1.5rem; line-height: 1.6; }
        main { width: min(100%, 34rem); border: 1px solid #e3e9e7; border-radius: 1.5rem; background: #fff; padding: 2rem; box-shadow: 0 8px 30px rgb(24 42 38 / .05); }
        h1 { margin: 0 0 .75rem; font-size: clamp(1.6rem, 4vw, 2.2rem); line-height: 1.2; letter-spacing: -.03em; }
        p { margin: 0 0 1rem; color: #3f4d4a; }
        .note { font-size: .9rem; color: #566360; }
        .button { display: inline-flex; align-items: center; justify-content: center; min-height: 2.75rem; padding: .75rem 1.35rem; border: 0; border-radius: 999px; background: #14201f; color: #fff; font: inherit; font-weight: 600; text-decoration: none; cursor: pointer; }
        .button:hover { background: #303737; }
        .button:focus-visible { outline: 3px solid #176b68; outline-offset: 3px; }
    </style>
</head>
<body>
    <main aria-live="polite">
        <div data-offline-state hidden>
            <h1>Brak połączenia z internetem</h1>
            <p>Nie można teraz pobrać strony Aikwarium. Sprawdź połączenie z siecią i spróbuj ponownie.</p>
        </div>
        <div data-unavailable-state>
            <h1>Serwis chwilowo nie odpowiada. Spróbuj ponownie za chwilę.</h1>
            <p>Połączenie z siecią jest aktywne, ale serwer Aikwarium nie odpowiedział na żądanie.</p>
        </div>
        <p class="note">Prywatne strony konta i zbiorników nie są zapisywane w pamięci offline przeglądarki.</p>
        <button type="button" class="button" data-retry>Spróbuj ponownie</button>
        <noscript>
            <p class="note">Włącz JavaScript lub <a href="/">wróć na stronę główną</a>.</p>
        </noscript>
    </main>
    <script>
        (() => {
            const offlineState = document.querySelector('[data-offline-state]');
            const unavailableState = document.querySelector('[data-unavailable-state]');
            const retryButton = document.querySelector('[data-retry]');

            const syncState = () => {
                const isOffline = navigator.onLine === false;
                if (offlineState) {
                    offlineState.hidden = !isOffline;
                }
                if (unavailableState) {
                    unavailableState.hidden = isOffline;
                }
                document.title = isOffline
                    ? 'Brak połączenia — Aikwarium'
                    : 'Serwis chwilowo nie odpowiada — Aikwarium';
            };

            syncState();

            if (retryButton) {
                retryButton.addEventListener('click', () => {
                    window.location.reload();
                });
            }

            window.addEventListener('offline', syncState);
            window.addEventListener('online', () => {
                window.location.reload();
            });
        })();
    </script>
</body>
</html>
