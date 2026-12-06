<section aria-label="Filtrowanie promocji" class="mt-8">
    <x-card>
        <form method="GET" action="{{ $action }}" class="listing-filter-form">
            <x-listing-filter-fields
                :filter-state="$filterState"
                :areas="$areas"
                id-prefix="promo"
                all-cities-value="wszystkie"
            />
            <div class="flex flex-wrap items-center gap-2">
                <x-button type="submit">Pokaż wyniki</x-button>
                @if ($filterState->hasActiveFilters())
                    <x-button variant="secondary" :href="$filterState->clearUrl">Wyczyść filtry</x-button>
                @endif
            </div>
        </form>
    </x-card>
</section>
