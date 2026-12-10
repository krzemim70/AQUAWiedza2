@props(['categoryUnsubscribeUrl' => null, 'categoryUnsubscribeLabel' => null])
<x-mail::layout>
@isset($title)
<x-slot:title>{{ $title }}</x-slot:title>
@endisset

{{-- Header --}}
<x-slot:header>
<x-mail::header>
Aikwarium
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
<p>{{ __('mail.reason') }}</p>

<p>
<a href="{{ route('account.notifications') }}">{{ __('mail.manage_notifications') }}</a> · <a href="{{ route('account') }}">{{ __('mail.settings') }}</a>
@if (is_string($categoryUnsubscribeUrl) && $categoryUnsubscribeUrl !== '')
 · <a href="{{ $categoryUnsubscribeUrl }}">{{ is_string($categoryUnsubscribeLabel) && $categoryUnsubscribeLabel !== '' ? $categoryUnsubscribeLabel : 'Wypisz się z tej kategorii' }}</a>
@endif
</p>
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
