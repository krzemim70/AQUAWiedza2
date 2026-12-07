<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="32x32">
    <link rel="icon" type="image/svg+xml" href="{{ asset('icons/aikwarium-icon.svg') }}">
    <link rel="apple-touch-icon" href="{{ asset('icons/apple-touch-icon.png') }}">
    <link rel="preload" href="{{ asset('fonts/inter/inter-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ asset('fonts/inter/inter-latin-ext-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
    <meta name="theme-color" content="#176b68">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Aikwarium">
    @php
        $isPrivateRoute = request()->is(
            'moje-akwarium', 'moje-akwarium/*',
            'moje-konto', 'moje-konto/*',
            'koszyk', 'koszyk/*',
            'zamowienia', 'zamowienia/*',
            'zgody', 'zgody/*',
            'admin', 'admin/*',
            'panel-sklepu', 'panel-sklepu/*',
            'doradca/moj-zbiornik', 'doradca/moj-zbiornik/*',
            'doradca/kreator', 'doradca/kreator/*',
            'logowanie', 'rejestracja', 'rejestracja/*', 'haslo/*', 'weryfikacja*',
        );
        $seoOverride = $isPrivateRoute ? null : app(\App\Domain\Seo\Contracts\PublicSeo::class)->forPath(request()->getPathInfo());
        $seoTitle = $seoOverride !== null ? e($seoOverride->title) : View::yieldContent('title', 'Aikwarium');
        $hasDescription = ! $isPrivateRoute && ($seoOverride !== null || View::hasSection('description'));
        $seoDescription = $seoOverride !== null ? e($seoOverride->description) : View::yieldContent('description');
        $customImage = trim(View::yieldContent('image'));
        $ogImage = url($customImage !== '' ? $customImage : config('seo.default_image'));
        $ogImageWidth = $customImage === '' ? '1600' : trim(View::yieldContent('image_width'));
        $ogImageHeight = $customImage === '' ? '1000' : trim(View::yieldContent('image_height'));
        $ogType = trim(View::yieldContent('og_type'));
        $ogType = $ogType !== '' ? $ogType : 'website';
        $customRobots = trim(View::yieldContent('robots'));
        $customCanonical = trim(View::yieldContent('canonical'));
        $canonicalUrl = $customCanonical !== '' ? $customCanonical : url()->current();
        $robotsDisallowsIndex = $customRobots !== '' && str_contains(strtolower($customRobots), 'noindex');
    @endphp
    <title>{!! $seoTitle !!}</title>
    {{-- Strona jest indeksowana tylko wtedy, gdy ma opis (z widoku lub nadpisania SEO) i serwis jest indeksowalny (config seo.indexable). --}}
    @if (config('seo.indexable') && $hasDescription)
        <meta name="description" content="{!! $seoDescription !!}">
        @if (! $robotsDisallowsIndex)
            <link rel="canonical" href="{{ $canonicalUrl }}">
        @endif
        @if ($customRobots !== '')
            <meta name="robots" content="{{ $customRobots }}">
        @elseif (View::hasSection('noindex'))
            <meta name="robots" content="noindex">
        @endif
    @else
        <meta name="robots" content="{{ $customRobots !== '' ? $customRobots : 'noindex' }}">
    @endif
    @if ($hasDescription)
        <meta property="og:type" content="{{ $ogType }}">
        <meta property="og:site_name" content="Aikwarium">
        <meta property="og:locale" content="pl_PL">
        <meta property="og:title" content="{!! $seoTitle !!}">
        <meta property="og:description" content="{!! $seoDescription !!}">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:image" content="{{ $ogImage }}">
        @if ($ogImageWidth !== '' && $ogImageHeight !== '')
            <meta property="og:image:width" content="{{ $ogImageWidth }}">
            <meta property="og:image:height" content="{{ $ogImageHeight }}">
        @endif
        <meta name="twitter:card" content="summary_large_image">
    @endif
    @stack('head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <x-header />
    <main id="main" class="@yield('main', 'page-shell public-page')" tabindex="-1">@yield('content')</main>
    <x-footer />
    @auth
        <x-cart-added-modal />
    @endauth
    <x-cookie-banner />
</body>
</html>
