@extends('errors.layout', [
    'heading' => 'Wystąpił błąd',
    'description' => 'Nie udało się wyświetlić strony. Spróbuj ponownie za chwilę.',
    'hideLinks' => true,
])

@section('extra')
    @php
        $contactEmail = config('mail.contact_address') ?: config('mail.from.address');
        $hasRealContact = is_string($contactEmail)
            && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false
            && ! str_ends_with(strtolower($contactEmail), '@example.com');
    @endphp
    <form method="GET" class="mt-6 flex flex-wrap gap-3">
        <x-button type="submit">Spróbuj ponownie</x-button>
    </form>
    @if ($hasRealContact)
        <p class="!mb-0 mt-4 text-sm text-muted">
            Jeśli problem się powtarza, napisz na: {{ $contactEmail }}.
        </p>
    @endif
@endsection
