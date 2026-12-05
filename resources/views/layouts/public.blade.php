<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" type="image/svg+xml" href="{{ asset('icons/aikwarium-icon.svg') }}">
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
    @endphp
    <title>{!! $seoTitle !!}</title>
    {{-- Strona jest indeksowana tylko wtedy, gdy ma opis (z widoku lub nadpisania SEO) i serwis jest indeksowalny (config seo.indexable). --}}
    @if (config('seo.indexable') && $hasDescription)
        <meta name="description" content="{!! $seoDescription !!}">
        <link rel="canonical" href="{{ url()->current() }}">
        @hasSection('noindex')
            <meta name="robots" content="noindex">
        @endif
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Aikwarium">
        <meta property="og:locale" content="pl_PL">
        <meta property="og:title" content="{!! $seoTitle !!}">
        <meta property="og:description" content="{!! $seoDescription !!}">
        <meta property="og:url" content="{{ url()->current() }}">
        <meta property="og:image" content="{{ url(View::yieldContent('image') ?: config('seo.default_image')) }}">
    @else
        <meta name="robots" content="noindex">
    @endif
    @stack('head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <x-header />
    <main id="main" class="@yield('main', 'page-shell public-page')" tabindex="-1">@yield('content')</main>
    <x-footer />
</body>
</html>
