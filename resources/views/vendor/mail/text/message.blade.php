@props(['categoryUnsubscribeUrl' => null, 'categoryUnsubscribeLabel' => null])
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        Aikwarium
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
{{ __('mail.reason') }}

{{ __('mail.manage_notifications') }}: {{ route('account.notifications') }}
{{ __('mail.settings') }}: {{ route('account') }}
@if (is_string($categoryUnsubscribeUrl) && $categoryUnsubscribeUrl !== '')
{{ is_string($categoryUnsubscribeLabel) && $categoryUnsubscribeLabel !== '' ? $categoryUnsubscribeLabel : 'Wypisz się z tej kategorii' }}: {{ $categoryUnsubscribeUrl }}
@endif
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
