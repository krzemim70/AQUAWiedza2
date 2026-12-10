@extends('layouts.public')

@section('title', 'Logowanie | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>Logowanie</h1>
    @include('auth._messages')
    <form method="POST" action="{{ route('login', array_filter(['wroc' => $returnTo])) }}">
        @csrf
        @if ($returnTo)
            <input type="hidden" name="wroc" value="{{ $returnTo }}">
        @endif
        <div class="field">
            <label for="login-email">E-mail</label>
            <input id="login-email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="email" @error('email') aria-invalid="true" aria-describedby="login-email-error" @enderror>
            @error('email')<p id="login-email-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="login-password">Hasło</label>
            <div class="mt-2 flex items-center gap-2">
                <input id="login-password" class="!mt-0 flex-1" type="password" name="password" required autocomplete="current-password" @error('password') aria-invalid="true" aria-describedby="login-password-error" @enderror>
                <x-button type="button" variant="secondary" class="min-h-11 shrink-0" data-password-toggle="login-password" aria-pressed="false" aria-controls="login-password">Pokaż hasło</x-button>
            </div>
            @error('password')<p id="login-password-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="login-remember" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                <input id="login-remember" type="checkbox" name="remember" value="1" class="shrink-0" @checked(old('remember'))>
                <span>Zapamiętaj mnie</span>
            </label>
        </div>
        <p><x-button type="submit">Zaloguj się</x-button></p>
    </form>
    @include('auth._social')
    <p><a href="{{ route('password.request') }}">Nie pamiętam hasła</a> · <a href="{{ route('register') }}">Załóż konto</a> · <a href="{{ route('verification.notice') }}">Nie dotarł link potwierdzający?</a></p>
</div>
@endsection
