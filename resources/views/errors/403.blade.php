@php
    $isVerification = request()->routeIs('verification.verify');
@endphp
@extends('errors.layout', $isVerification
    ? [
        'code' => 403,
        'heading' => 'Link do weryfikacji jest nieważny',
        'description' => 'Link wygasł albo został już użyty. Poproś o nowy link do potwierdzenia adresu e-mail.',
        'hasPrimaryAction' => true,
    ]
    : [
        'code' => 403,
        'heading' => 'Brak dostępu',
        'description' => 'Nie masz uprawnień, aby wyświetlić tę stronę.',
        'showBack' => true,
    ])

@section('action')
    @if ($isVerification)
        <x-button :href="route('verification.notice')">Poproś o nowy link</x-button>
    @endif
@endsection

@section('note')
    @unless ($isVerification)
        <p class="error-note">
            Jeśli uważasz, że to pomyłka, napisz do nas przez <a href="{{ route('page', 'kontakt') }}">stronę kontaktu</a>.
        </p>
    @endunless
@endsection
