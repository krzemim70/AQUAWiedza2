@extends('errors.layout', [
    'code' => 500,
    'standalone' => true,
    'heading' => 'Wystąpił błąd',
    'description' => 'Nie udało się wyświetlić strony. Spróbuj ponownie za chwilę.',
    'hasPrimaryAction' => true,
])

@section('action')
    <form method="GET">
        <x-button type="submit">Spróbuj ponownie</x-button>
    </form>
@endsection

@section('note')
    @php
        $contactEmail = config('mail.contact_address') ?: config('mail.from.address');
        $hasRealContact = is_string($contactEmail)
            && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false
            && ! str_ends_with(strtolower($contactEmail), '@example.com');
    @endphp
    @if ($hasRealContact)
        <p class="error-note">
            Jeśli problem się powtarza, napisz na: {{ $contactEmail }}.
        </p>
    @endif
@endsection
