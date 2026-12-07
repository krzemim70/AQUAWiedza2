@php
    $statusCode = isset($code) && is_int($code)
        ? $code
        : (isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
            ? $exception->getStatusCode()
            : null);
    $isStandalone = (bool) ($standalone ?? false) || in_array($statusCode, [500, 503], true);
    $isPanelRequest = ! $isStandalone && request()->is('admin', 'admin/*', 'panel-sklepu', 'panel-sklepu/*');
    $usePublicChrome = ! $isStandalone
        && ! $isPanelRequest
        && ! config('blade-icons.components.disabled', false);

    $publicHeaderHtml = null;
    $publicFooterHtml = null;
    if ($usePublicChrome) {
        try {
            $publicHeaderHtml = view('components.header')->render();
            $publicFooterHtml = view('components.footer')->render();
        } catch (\Throwable) {
            $publicHeaderHtml = null;
            $publicFooterHtml = null;
            $usePublicChrome = false;
        }
    }

    $homeHref = '/';
    $shopHref = '/sklep';
    if (! $isStandalone) {
        try {
            $homeHref = route('home');
            $shopHref = route('shop.index');
        } catch (\Throwable) {
            $homeHref = '/';
            $shopHref = '/sklep';
        }
    }

    $backUrl = null;
    if (! $isStandalone && (bool) ($showBack ?? false)) {
        $referer = request()->headers->get('referer');
        if (is_string($referer) && $referer !== '' && ! str_contains($referer, "\r") && ! str_contains($referer, "\n")) {
            $parsed = parse_url($referer);
            $sameHost = is_array($parsed)
                && (! isset($parsed['host']) || strcasecmp($parsed['host'], request()->getHost()) === 0)
                && (! isset($parsed['scheme']) || in_array(strtolower($parsed['scheme']), ['http', 'https'], true));
            if ($sameHost) {
                $path = $parsed['path'] ?? '/';
                if (is_string($path) && ! str_starts_with($path, '//')) {
                    $query = isset($parsed['query']) ? '?'.$parsed['query'] : '';
                    $candidate = (str_starts_with($path, '/') ? $path : '/'.$path).$query;
                    $current = request()->getRequestUri();
                    $allowSamePath = ! request()->isMethodSafe();
                    if ($candidate !== '/' && ($allowSamePath || $candidate !== $current)) {
                        $backUrl = $candidate;
                    }
                }
            }
        }
    }

    $primaryActionProvided = (bool) ($hasPrimaryAction ?? false);
    $shopIsPrimary = ! $primaryActionProvided && (bool) ($shopPrimary ?? false);
    $backIsPrimary = ! $primaryActionProvided && ! $shopIsPrimary && (bool) ($backPrimary ?? false) && $backUrl !== null;
    $homeIsPrimary = ! $primaryActionProvided && ! $shopIsPrimary && ! $backIsPrimary;
    $backLabelText = isset($backLabel) && is_string($backLabel) && $backLabel !== '' ? $backLabel : 'Wróć';

    $viteMarkup = null;
    $viteEntries = $usePublicChrome
        ? ['resources/css/app.css', 'resources/js/app.js']
        : ['resources/css/app.css'];
    try {
        if (\Illuminate\Support\Facades\Vite::isRunningHot() || \Illuminate\Support\Facades\Vite::manifestHash() !== null) {
            $renderedVite = (string) app(\Illuminate\Foundation\Vite::class)($viteEntries);
            if ($renderedVite !== '') {
                $viteMarkup = $renderedVite;
            }
        }
    } catch (\Throwable) {
        $viteMarkup = null;
    }
@endphp
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="/icons/aikwarium-icon.svg">
    <meta name="theme-color" content="#176b68">
    <title>{{ $heading }} | Aikwarium</title>
    <meta name="robots" content="noindex">
    @if ($viteMarkup !== null)
        {!! $viteMarkup !!}
    @else
        <style>
            :root {
                --color-ink: #14201f;
                --color-text-2: #3f4d4a;
                --color-muted: #566360;
                --color-aqua: #176b68;
                --color-aqua-700: #11524f;
                --color-focus: #2f8f88;
                --color-surface: #ffffff;
                --color-surface-hover: #f3f7f5;
                --color-border-input: #768480;
                --color-line: #e3e9e7;
                --color-canvas: #fafbfa;
                --radius-md: 0.375rem;
                --radius-lg: 0.5rem;
                --max-width-page: 80rem;
                color: var(--color-ink);
                background: var(--color-canvas);
                font-family: ui-sans-serif, system-ui, -apple-system, sans-serif;
                font-size: 16px;
            }
            *, *::before, *::after { box-sizing: border-box; }
            [hidden] { display: none !important; }
            body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; line-height: 1.6; }
            a { color: var(--color-aqua); text-decoration: none; font-weight: 500; }
            a:hover { text-decoration: underline; }
            :focus-visible { outline: 2px solid var(--color-focus); outline-offset: 2px; }
            button, input { font: inherit; }
            button { cursor: pointer; }
            .skip-link { position: absolute; left: 0.75rem; top: -4rem; z-index: 100; padding: 0.75rem 1rem; border-radius: var(--radius-md); background: var(--color-ink); color: var(--color-surface); }
            .skip-link:focus { top: 0.75rem; color: var(--color-surface); text-decoration: none; }
            .site-header { border-bottom: 1px solid var(--color-line); background: var(--color-surface); }
            .header-inner { width: 100%; max-width: var(--max-width-page); margin-inline: auto; padding: 0.75rem 1rem; display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; }
            .brand { color: var(--color-ink); display: inline-flex; align-items: center; gap: 0.5rem; font-size: 1.125rem; font-weight: 600; min-height: 2.75rem; }
            .brand:hover { text-decoration: none; }
            .brand-logo { width: 1.75rem; height: 1.75rem; flex: none; }
            .error-page { flex: 1; width: 100%; max-width: 44rem; margin: 0 auto; padding: 3rem 1rem 4rem; }
            .card { border: 1px solid var(--color-line); background: var(--color-surface); border-radius: var(--radius-lg); padding: 1.5rem; }
            h1 { margin: 0 0 0.75rem; color: var(--color-ink); font-size: clamp(1.75rem, 2.5vw, 2.25rem); font-weight: 600; line-height: 1.2; text-wrap: balance; }
            .lead { margin: 0; font-size: clamp(1rem, 1.5vw, 1.125rem); color: var(--color-text-2); max-width: 65ch; text-wrap: pretty; }
            .error-card p a { text-decoration: underline; text-underline-offset: 2px; }
            .error-search { margin-top: 1.5rem; display: flex; flex-wrap: wrap; align-items: flex-end; gap: 0.75rem; }
            .error-search-field { min-width: min(100%, 15rem); flex: 1; }
            label { display: block; color: var(--color-text-2); font-size: 0.875rem; font-weight: 500; margin-bottom: 0.25rem; }
            input { display: block; width: 100%; min-height: 2.75rem; padding: 0.75rem 1rem; border: 1px solid var(--color-border-input); border-radius: var(--radius-md); color: var(--color-ink); background: var(--color-surface); font-size: 1rem; line-height: 1.4; }
            .error-actions { margin-top: 1.5rem; display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; }
            .error-actions form { margin: 0; }
            .button { min-height: 2.75rem; min-width: 6rem; display: inline-flex; align-items: center; justify-content: center; gap: 0.5rem; border: 1px solid var(--color-aqua); border-radius: var(--radius-md); background: var(--color-aqua); color: var(--color-surface); font-weight: 500; font-size: 1rem; padding: 0.75rem 1.5rem; line-height: 1.25; text-decoration: none; }
            .button:hover { background: var(--color-aqua-700); border-color: var(--color-aqua-700); color: var(--color-surface); text-decoration: none; }
            .button-secondary { background: var(--color-surface); color: var(--color-ink); border-color: var(--color-border-input); }
            .button-secondary:hover { background: var(--color-surface-hover); color: var(--color-ink); border-color: var(--color-border-input); }
            .error-note { margin: 1rem 0 0; font-size: 0.875rem; color: var(--color-muted); }
            .error-code { margin: 1.5rem 0 0; padding-top: 1rem; border-top: 1px solid var(--color-line); font-size: 0.875rem; color: var(--color-muted); font-variant-numeric: tabular-nums; }
            .site-footer { border-top: 1px solid var(--color-line); background: var(--color-surface); color: var(--color-muted); }
            .site-footer > div { width: 100%; max-width: var(--max-width-page); margin: auto; padding: 1.5rem 1rem; display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap; }
            .footer-brand { font-weight: 600; color: var(--color-ink); }
            .site-footer nav { display: flex; gap: 0.25rem 1.5rem; flex-wrap: wrap; }
            .site-footer a { display: inline-flex; align-items: center; min-height: 2.75rem; color: var(--color-muted); font-size: 0.875rem; text-decoration: underline; text-underline-offset: 4px; }
            .site-footer a:hover { color: var(--color-ink); }
            @media (min-width: 768px) {
                .header-inner, .site-footer > div { padding-inline: 1.5rem; }
                .error-page { padding: 4rem 1.5rem 6rem; }
                .card { padding: 2rem; }
            }
        </style>
    @endif
</head>
<body>
    @if ($publicHeaderHtml !== null)
        {!! $publicHeaderHtml !!}
    @else
        <a class="skip-link" href="#main">Przejdź do treści</a>
        <header class="site-header">
            <div class="header-inner">
                <a class="brand" href="{{ $homeHref }}">
                    <svg class="brand-logo" viewBox="0 0 512 512" width="28" height="28" aria-hidden="true" focusable="false">
                        <rect width="512" height="512" rx="112" fill="var(--color-aqua)" />
                        <path d="M256 108c-62 84-112 146-112 204a112 112 0 0 0 224 0c0-58-50-120-112-204Z" fill="var(--color-surface)" />
                        <path d="M196 314c12 24 36 40 60 40" fill="none" stroke="var(--color-aqua)" stroke-linecap="round" stroke-width="24" />
                    </svg>
                    <span>Aikwarium</span>
                </a>
            </div>
        </header>
    @endif

    <main id="main" class="error-page" tabindex="-1">
        <x-card class="error-card">
            <h1>{{ $heading }}</h1>
            <p class="lead">{{ $description }}</p>
            @yield('extra')
            <div class="error-actions">
                @yield('action')
                @if ($backIsPrimary)
                    <x-button variant="primary" :href="$backUrl">{{ $backLabelText }}</x-button>
                @endif
                @if ($shopIsPrimary)
                    <x-button variant="primary" :href="$shopHref">Sklep</x-button>
                    <x-button variant="secondary" :href="$homeHref">Strona główna</x-button>
                @else
                    <x-button :variant="$homeIsPrimary ? 'primary' : 'secondary'" :href="$homeHref">Strona główna</x-button>
                    <x-button variant="secondary" :href="$shopHref">Sklep</x-button>
                @endif
                @if (! $backIsPrimary && ! $isStandalone && (bool) ($showBack ?? false))
                    @if ($backUrl !== null)
                        <x-button variant="secondary" :href="$backUrl">{{ $backLabelText }}</x-button>
                    @elseif ($usePublicChrome)
                        <x-button type="button" variant="secondary" data-history-back hidden>{{ $backLabelText }}</x-button>
                    @endif
                @endif
                @yield('secondary_actions')
            </div>
            @yield('note')
            @if ($statusCode !== null)
                <p class="error-code">Kod błędu: {{ $statusCode }}</p>
            @endif
        </x-card>
    </main>

    @if ($publicFooterHtml !== null)
        {!! $publicFooterHtml !!}
    @else
        <footer class="site-footer">
            <div>
                <span class="footer-brand">Aikwarium</span>
                <nav aria-label="Nawigacja pomocnicza">
                    <a href="{{ $homeHref }}">Strona główna</a>
                    <a href="{{ $shopHref }}">Sklep</a>
                </nav>
            </div>
        </footer>
    @endif
</body>
</html>
