<dialog
    id="cart-added-modal"
    class="cart-modal"
    aria-labelledby="cart-added-modal-title"
    data-cart-modal
    data-cart-add-url="{{ route('cart.add') }}"
    data-cart-url="{{ route('cart.show') }}"
    data-csrf="{{ csrf_token() }}"
>
    <div class="cart-modal-surface">
        <div class="cart-modal-header">
            <div class="cart-modal-title-wrap">
                <x-heroicon-o-check-circle class="cart-modal-check" aria-hidden="true" />
                <h2 id="cart-added-modal-title" class="cart-modal-title" tabindex="-1" data-cart-modal-title>Dodano do koszyka</h2>
            </div>
            <button
                type="button"
                class="button button-ghost cart-modal-close"
                data-cart-modal-close
                aria-label="Zamknij okno koszyka"
            >
                <x-heroicon-o-x-mark class="icon" aria-hidden="true" />
            </button>
        </div>

        <div class="cart-modal-body">
            <p class="sr-only" role="status" aria-live="polite" data-cart-modal-live></p>
            <p class="cart-modal-error" role="alert" data-cart-modal-error hidden></p>

            <div class="cart-modal-added" data-cart-modal-added>
                <div class="cart-modal-thumb-wrap" data-cart-modal-thumb-wrap hidden>
                    <img class="cart-modal-thumb" src="" alt="" width="72" height="72" loading="lazy" decoding="async" data-cart-modal-thumb>
                </div>
                <div class="cart-modal-added-info">
                    <a class="cart-modal-added-name" href="#" data-cart-modal-name></a>
                    <p class="cart-modal-added-meta" data-cart-modal-meta></p>
                    <p class="cart-modal-added-price tabular-nums" data-cart-modal-price></p>
                </div>
            </div>

            <div class="cart-modal-delivery" data-cart-modal-delivery hidden>
                <div class="cart-modal-delivery-head">
                    <x-heroicon-o-truck class="icon cart-modal-delivery-icon" aria-hidden="true" />
                    <p class="cart-modal-delivery-text tabular-nums" data-cart-modal-delivery-text></p>
                </div>
                <div
                    class="progress cart-modal-progress"
                    role="progressbar"
                    aria-valuemin="0"
                    aria-valuemax="100"
                    aria-valuenow="0"
                    aria-label="Postęp do darmowej dostawy"
                    data-cart-modal-progress
                >
                    <span style="width: 0%" data-cart-modal-progress-bar></span>
                </div>
                <p class="cart-modal-delivery-sub tabular-nums" data-cart-modal-delivery-sub></p>
            </div>

            <section class="cart-modal-suggestions" aria-labelledby="cart-modal-suggestions-heading" data-cart-modal-suggestions-section hidden>
                <h3 id="cart-modal-suggestions-heading" class="cart-modal-suggestions-heading" data-cart-modal-suggestions-heading>Dobierz z tej samej placówki</h3>
                <ul class="cart-modal-suggestions-list" data-cart-modal-suggestions-list></ul>
            </section>
        </div>

        <div class="cart-modal-footer">
            <button type="button" class="button button-secondary" data-cart-modal-close>Kontynuuj zakupy</button>
            <a href="{{ route('cart.show') }}" class="button" data-cart-modal-go>Przejdź do koszyka</a>
        </div>
    </div>
</dialog>
