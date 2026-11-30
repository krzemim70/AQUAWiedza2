<x-filament-panels::page>
    <p class="text-sm font-medium text-gray-700 dark:text-gray-300" role="status" aria-live="polite">
        {{ $this->photoStats['with_photo'] }} z {{ $this->photoStats['total'] }} gatunków ma zdjęcie
    </p>
    {{ $this->table }}
</x-filament-panels::page>
