<template x-if="{{ $showCredit }}">
    <p class="text-sm">
        <span x-text="[{{ $asset }}.author, {{ $asset }}.source].filter(Boolean).join(' · ')"></span>
        · <template x-if="{{ $asset }}.licence === 'cc_by_4'">
            <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>
        </template>
        <span x-text="{ cc0: 'CC0', own_photo: 'Zdjęcie własne', manufacturer_consent: 'Zgoda producenta' }[{{ $asset }}.licence]"></span>
        · <span x-text="{{ $kind ?? "'wycięto tło'" }}"></span>
    </p>
</template>
