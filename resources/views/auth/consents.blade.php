@extends('layouts.public')

@section('title', 'Zgody | Aikwarium')

@section('content')
<div class="auth-card">
    <h1>Zaakceptuj aktualne dokumenty</h1>
    <p>Aby korzystać z serwisu, potwierdź zapoznanie się z aktualnymi dokumentami.</p>
    @include('auth._messages')
    <form method="POST" action="{{ route('consents') }}">
        @csrf
        <div class="field">
            <div class="flex flex-wrap items-center gap-x-2 [&_a]:inline-flex [&_a]:min-h-11 [&_a]:items-center [&_a]:underline">
                <label for="consents-terms" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                    <input id="consents-terms" type="checkbox" name="terms" value="1" class="shrink-0" @checked(old('terms')) required @error('terms') aria-invalid="true" aria-describedby="consents-terms-error" @enderror>
                    <span>Akceptuję regulamin</span>
                </label>
                <a href="{{ route('page', 'regulamin') }}">Przeczytaj regulamin</a>
            </div>
            @error('terms')<p id="consents-terms-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <div class="flex flex-wrap items-center gap-x-2 [&_a]:inline-flex [&_a]:min-h-11 [&_a]:items-center [&_a]:underline">
                <label for="consents-privacy" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                    <input id="consents-privacy" type="checkbox" name="privacy" value="1" class="shrink-0" @checked(old('privacy')) required @error('privacy') aria-invalid="true" aria-describedby="consents-privacy-error" @enderror>
                    <span>Zapoznałem(-am) się z polityką prywatności</span>
                </label>
                <a href="{{ route('page', 'prywatnosc') }}">Przeczytaj politykę prywatności</a>
            </div>
            @error('privacy')<p id="consents-privacy-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="consents-adult" class="!mb-0 flex min-h-11 cursor-pointer items-center gap-2">
                <input id="consents-adult" type="checkbox" name="adult" value="1" class="shrink-0" @checked(old('adult')) required @error('adult') aria-invalid="true" aria-describedby="consents-adult-error" @enderror>
                <span>Oświadczam, że jestem pełnoletni(-a)</span>
            </label>
            @error('adult')<p id="consents-adult-error" class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="field">
            <label for="consents-newsletter" class="!mb-0 flex min-h-11 cursor-pointer items-start gap-2 py-2">
                <input id="consents-newsletter" type="checkbox" name="newsletter" value="1" class="mt-1 shrink-0" @checked(old('newsletter'))>
                <span>Chcę otrzymywać informacje e-mail (opcjonalnie, można wycofać w każdej chwili)</span>
            </label>
        </div>
        <p><x-button type="submit">Zapisz i przejdź dalej</x-button></p>
    </form>
    <x-button variant="secondary" :href="route('account.privacy')">Prywatność konta</x-button>
</div>
@endsection
