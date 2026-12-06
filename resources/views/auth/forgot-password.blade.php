@extends('layouts.public')

@section('title', 'Reset hasła | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>Reset hasła</h1>
    @include('auth._messages')
    <form method="POST" action="{{ route('password.email') }}">
        @csrf
        <div class="field">
            <label for="forgot-email">E-mail</label>
            <input id="forgot-email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email" @error('email') aria-invalid="true" aria-describedby="forgot-email-error" @enderror>
            @error('email')<p id="forgot-email-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <p><x-button type="submit">Wyślij link do resetu hasła</x-button></p>
    </form>
</div>
@endsection
