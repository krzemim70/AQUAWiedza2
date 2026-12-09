<a class="skip-link" href="#main">Przejdź do treści</a>
<header class="site-header">
    <div class="header-inner">
        <a class="brand" href="{{ route('home') }}">
            <svg class="brand-logo" viewBox="0 0 512 512" width="28" height="28" aria-hidden="true" focusable="false">
                <rect width="512" height="512" rx="112" fill="var(--color-aqua)" />
                <path d="M256 108c-62 84-112 146-112 204a112 112 0 0 0 224 0c0-58-50-120-112-204Z" fill="var(--color-surface)" />
                <path d="M196 314c12 24 36 40 60 40" fill="none" stroke="var(--color-aqua)" stroke-linecap="round" stroke-width="24" />
            </svg>
            <span>Aikwarium</span>
        </a>
        <form class="header-search" method="GET" action="{{ route('catalog.search') }}" role="search">
            <label for="header-search-q" class="sr-only">Szukaj w katalogu</label>
            <input
                id="header-search-q"
                class="header-search-input"
                type="search"
                name="q"
                value="{{ request()->routeIs('catalog.search') && is_string(request()->query('q')) ? request()->query('q') : '' }}"
                placeholder="Szukaj ryb, roślin, sprzętu"
                autocomplete="off"
            >
            <button type="submit" class="header-search-submit" aria-label="Szukaj w katalogu">
                <x-heroicon-o-magnifying-glass class="icon" aria-hidden="true" />
            </button>
        </form>
        <div class="header-actions">
            <a class="header-search-mobile" href="{{ route('catalog.search') }}" @if(request()->routeIs('catalog.search')) aria-current="page" @endif>
                <x-heroicon-o-magnifying-glass class="icon" aria-hidden="true" />
                <span>Szukaj</span>
            </a>
            <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="site-nav" data-nav-toggle>
                <span class="sr-only">Menu</span>
                <x-heroicon-o-bars-3 class="icon-open" aria-hidden="true" />
                <x-heroicon-o-x-mark class="icon-close" aria-hidden="true" />
            </button>
        </div>
        @php
            $creatorEnabled = (bool) app(\App\Domain\Settings\Settings::class)->get(\App\Domain\Settings\SettingKey::CreatorEnabled);
        @endphp
        <nav class="site-nav" id="site-nav" aria-label="Nawigacja główna">
            @auth
                @php
                    $userId = (int) auth()->id();
                    $cartItemsCount = app(\App\Domain\Shops\Actions\ListCart::class)->countFor($userId);
                    $unreadOrderMessages = app(\App\Domain\Shops\OrderMessages::class)->unreadCountForCustomer($userId);
                    $unreadServiceMessages = app(\App\Domain\Shops\Services\ServiceRequestMessages::class)->unreadCountForCustomer($userId);
                    $totalUnreadAccountMessages = $unreadOrderMessages + $unreadServiceMessages;
                    $accountActive = request()->routeIs('account*', 'orders.*');
                    $cartLabel = $cartItemsCount === 1
                        ? '1 sztuka w koszyku'
                        : (in_array($cartItemsCount % 10, [2, 3, 4], true) && ! in_array($cartItemsCount % 100, [12, 13, 14], true)
                            ? $cartItemsCount.' sztuki w koszyku'
                            : $cartItemsCount.' sztuk w koszyku');
                    $formatUnread = static fn (int $count): string => $count === 1
                        ? '1 nieprzeczytana wiadomość'
                        : (in_array($count % 10, [2, 3, 4], true) && ! in_array($count % 100, [12, 13, 14], true)
                            ? $count.' nieprzeczytane wiadomości'
                            : $count.' nieprzeczytanych wiadomości');
                    $unreadLabel = $formatUnread($unreadOrderMessages);
                    $unreadServiceLabel = $formatUnread($unreadServiceMessages);
                    $unreadTotalLabel = $formatUnread($totalUnreadAccountMessages);
                @endphp
                <a href="{{ route('shop.index') }}" @if(request()->routeIs('shop.*', 'services.index', 'services.category', 'services.show')) aria-current="page" @endif>Sklep</a>
                <a href="{{ route('promotions.index') }}" @if(request()->routeIs('promotions.*')) aria-current="page" @endif>Promocje</a>
                <a class="advisor-nav-link" href="{{ route('advisor') }}" @if(request()->routeIs('advisor', 'advisor.*')) aria-current="page" @endif>Doradca</a>
                @if ($creatorEnabled)
                    <a href="{{ route('creator.show') }}" @if(request()->routeIs('creator.*')) aria-current="page" @endif>Kreator</a>
                @endif
                <a href="{{ route('aquarium.index') }}" @if(request()->routeIs('aquarium.index', 'aquarium.tank', 'plans.*')) aria-current="page" @endif>Moje akwarium</a>
                <a href="{{ route('calculators.index') }}" @if(request()->routeIs('calculators.*', 'aquarium.redfield')) aria-current="page" @endif>Kalkulatory</a>
                <a href="{{ route('cart.show') }}" data-cart-nav-link @if(request()->routeIs('cart.*')) aria-current="page" @endif>
                    Koszyk
                    @if ($cartItemsCount > 0)
                        <span class="nav-badge tabular-nums" data-cart-badge aria-label="{{ $cartLabel }}">{{ $cartItemsCount }}</span>
                    @endif
                </a>
                <details class="nav-account">
                    <summary @class(['nav-account-active' => $accountActive])>
                        <span>Konto</span>
                        @if ($totalUnreadAccountMessages > 0)
                            <span class="nav-badge tabular-nums" aria-label="{{ $unreadTotalLabel }}">{{ $totalUnreadAccountMessages }}</span>
                        @endif
                        <x-heroicon-o-chevron-down class="nav-account-chevron" aria-hidden="true" />
                    </summary>
                    <div class="nav-account-menu">
                        <a href="{{ route('account') }}" @if(request()->routeIs('account', 'account.privacy*')) aria-current="page" @endif>Moje konto</a>
                        <a href="{{ route('orders.index') }}" @if(request()->routeIs('orders.*')) aria-current="page" @endif>
                            Moje zamówienia
                            @if ($unreadOrderMessages > 0)
                                <span class="nav-badge tabular-nums" aria-label="{{ $unreadLabel }}">{{ $unreadOrderMessages }}</span>
                            @endif
                        </a>
                        <a href="{{ route('account.service-requests.index') }}" @if(request()->routeIs('account.service-requests.*')) aria-current="page" @endif>
                            Moje zgłoszenia usług
                            @if ($unreadServiceMessages > 0)
                                <span class="nav-badge tabular-nums" aria-label="{{ $unreadServiceLabel }}">{{ $unreadServiceMessages }}</span>
                            @endif
                        </a>
                        <form method="POST" action="{{ route('logout') }}">@csrf<button class="nav-logout" type="submit">Wyloguj</button></form>
                    </div>
                </details>
            @else
                <a href="{{ route('shop.index') }}" @if(request()->routeIs('shop.*', 'services.index', 'services.category', 'services.show')) aria-current="page" @endif>Sklep</a>
                <a href="{{ route('promotions.index') }}" @if(request()->routeIs('promotions.*')) aria-current="page" @endif>Promocje</a>
                <a class="advisor-nav-link" href="{{ route('drop.show') }}" @if(request()->routeIs('drop.*')) aria-current="page" @endif>Doradca</a>
                @if ($creatorEnabled)
                    <a href="{{ route('creator.show') }}" @if(request()->routeIs('creator.*')) aria-current="page" @endif>Kreator</a>
                @endif
                <a href="{{ route('calculators.index') }}" @if(request()->routeIs('calculators.*')) aria-current="page" @endif>Kalkulatory</a>
                <a href="{{ route('page', 'dla-sklepow') }}" @if(request()->is('dla-sklepow')) aria-current="page" @endif>Dla sklepów</a>
                <a href="{{ route('login') }}" @if(request()->routeIs('login')) aria-current="page" @endif>Zaloguj się</a>
                <a class="nav-signup" href="{{ route('register') }}" @if(request()->routeIs('register*')) aria-current="page" @endif>Załóż konto</a>
            @endauth
        </nav>
    </div>
</header>
