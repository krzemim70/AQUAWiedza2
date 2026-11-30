<x-filament-panels::page>
    @unless ($this->canSubmit)
        <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-100" role="status">
            <p class="font-medium">{{ $this->eligibilityMessage }}</p>
            <p class="mt-2">
                <a href="{{ route('shops.terms.show') }}" class="underline font-semibold" target="_blank" rel="noopener">
                    Zobacz aktualny Regulamin dla Sklepów
                </a>
            </p>
        </div>
    @endunless

    {{ $this->table }}
</x-filament-panels::page>
