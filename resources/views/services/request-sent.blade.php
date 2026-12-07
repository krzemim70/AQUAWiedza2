@extends('layouts.public')

@section('title', 'Zgłoszenie usługi wysłane | Aikwarium')

@section('content')
    <div class="mx-auto max-w-2xl">
        <x-card>
            <h1>Zgłoszenie zostało wysłane</h1>
            @if ($publicId !== null)
                <p>Twoje zgłoszenie usługi <strong>{{ $serviceTitle ?? 'usługa akwarystyczna' }}</strong> zostało przekazane do firmy <strong>{{ $shopName ?? 'usługodawcy' }}</strong>.</p>
                <p>Numer zgłoszenia: <strong class="tabular-nums">{{ $publicId }}</strong>.</p>
                <p>Jeśli podano adres e-mail, wysłaliśmy na niego potwierdzenie oraz prześlemy informacje o zmianie statusu. Firma skontaktuje się z Tobą bezpośrednio.</p>
            @else
                <p>Twoje zgłoszenie zostało przekazane do usługodawcy.</p>
            @endif
            <div class="mt-6 flex flex-wrap gap-3">
                <x-button :href="route('home')">Wróć na stronę główną</x-button>
                @guest
                    <x-button variant="secondary" :href="route('login')">Zaloguj się</x-button>
                @endguest
            </div>
        </x-card>
    </div>
@endsection
