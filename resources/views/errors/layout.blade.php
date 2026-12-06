@php
    $statusCode = isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
        ? $exception->getStatusCode()
        : null;
    $shouldHideLinks = (bool) ($hideLinks ?? false) || in_array($statusCode, [500, 503], true);
    $primaryActionProvided = (bool) ($hasPrimaryAction ?? false);
@endphp
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }} | Aikwarium</title>
    <meta name="robots" content="noindex">
    @if (Vite::isRunningHot() || Vite::manifestHash())
        <link rel="stylesheet" href="{{ Vite::asset('resources/css/app.css') }}">
    @endif
</head>
<body class="bg-canvas">
    <main class="m-auto w-full max-w-3xl px-4 py-12 sm:px-6">
        <x-card>
            <h1 class="text-balance">{{ $heading }}</h1>
            <p class="lead">{{ $description }}</p>
            @yield('extra')
            @unless ($shouldHideLinks)
                <div class="mt-6 flex flex-wrap gap-3">
                    @yield('action')
                    <x-button :variant="$primaryActionProvided ? 'secondary' : 'primary'" :href="route('home')">Strona główna</x-button>
                    <x-button variant="secondary" :href="route('page', 'kontakt')">Kontakt</x-button>
                </div>
            @endunless
        </x-card>
    </main>
</body>
</html>
