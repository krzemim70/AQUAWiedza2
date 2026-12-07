<footer class="site-footer">
    <div>
        <span class="footer-brand">Aikwarium</span>
        <nav aria-label="Informacje">
            <a href="{{ route('calculators.index') }}">Kalkulatory</a>
            <a href="{{ route('page', 'regulamin') }}">Regulamin</a>
            <a href="{{ route('page', 'prywatnosc') }}">Polityka prywatności</a>
            <a href="{{ route('page', 'zasady-plasowania') }}">Zasady plasowania</a>
            <a href="{{ request()->fullUrlWithQuery(['ustawienia-ciasteczek' => '1']) }}#ustawienia-ciasteczek" data-cookie-open>Ustawienia ciasteczek</a>
            <a href="{{ route('page', 'kontakt') }}">Kontakt</a>
            <a href="{{ route('page', 'dla-sklepow') }}">Dla sklepów</a>
        </nav>
    </div>
</footer>
