@extends('layouts.public')

@section('title', 'Nowe hasło | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>Nowe hasło</h1>
    @include('auth._messages')
    <form method="POST" action="{{ route('password.update') }}">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div class="field">
            <label for="reset-email">E-mail</label>
            <input id="reset-email" type="email" name="email" value="{{ old('email', $email) }}" required autocomplete="email" @error('email') aria-invalid="true" aria-describedby="reset-email-error" @enderror>
            @error('email')<p id="reset-email-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="reset-password">Nowe hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="reset-password" class="!mt-0 flex-1" type="password" name="password" required autocomplete="new-password" @error('password') aria-invalid="true" aria-describedby="reset-password-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="reset-password" aria-pressed="false" aria-controls="reset-password">Pokaż hasło</x-button>
            </div>
            @error('password')<p id="reset-password-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="reset-password-confirmation">Powtórz hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="reset-password-confirmation" class="!mt-0 flex-1" type="password" name="password_confirmation" required autocomplete="new-password" @error('password_confirmation') aria-invalid="true" aria-describedby="reset-password-confirmation-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="reset-password-confirmation" aria-pressed="false" aria-controls="reset-password-confirmation">Pokaż hasło</x-button>
            </div>
            @error('password_confirmation')<p id="reset-password-confirmation-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p><x-button type="submit">Zmień hasło</x-button></p>
    </form>
</div>
@endsection
