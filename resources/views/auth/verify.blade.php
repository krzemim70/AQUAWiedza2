@extends('layouts.public')

@section('title', 'Potwierdzenie adresu | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>Potwierdź adres e-mail</h1>
    @include('auth._messages')
    <p>Kliknij link z wiadomości, którą wysłaliśmy po rejestracji. Możesz zamówić nowy link.</p>
    <form method="POST" action="{{ route('verification.send') }}">
        @csrf
        <div class="field">
            <label for="verify-email">E-mail</label>
            <input id="verify-email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email" @error('email') aria-invalid="true" aria-describedby="verify-email-error" @enderror>
            @error('email')<p id="verify-email-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p><x-button type="submit">Wyślij ponownie link</x-button></p>
    </form>
</div>
@endsection
