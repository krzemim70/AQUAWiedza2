<div class="creator-card-actions">
    <template x-if="qtyOf('{{ $area }}', item.id) === 0">
        <button type="button" class="creator-add-btn" :aria-label="'Dodaj do zestawu: ' + item.name" @click="setQty('{{ $area }}', item.id, 1)">+ Dodaj</button>
    </template>
    <template x-if="qtyOf('{{ $area }}', item.id) > 0">
        <div class="creator-qty-stepper">
            <button
                type="button"
                class="creator-qty-btn"
                :aria-label="'Zmniejsz ilość: ' + item.name"
                @click="stepQty('{{ $area }}', item.id, -1)"
            >−</button>
            <span class="creator-qty-value tabular-nums" x-text="qtyOf('{{ $area }}', item.id) + ' szt.'"></span>
            <button
                type="button"
                class="creator-qty-btn"
                :aria-label="'Zwiększ ilość: ' + item.name"
                @click="stepQty('{{ $area }}', item.id, 1)"
            >+</button>
        </div>
    </template>
    <a class="inline-flex min-h-11 items-center text-sm" :aria-label="'Szczegóły: ' + item.name" :href="catalogUrl('{{ $area }}', item.id)" target="_blank" rel="noopener">Szczegóły</a>
</div>
