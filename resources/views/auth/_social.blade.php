@inject('socialProviders', 'App\Domain\IdentityAccess\SocialProviders')
@php($social = array_filter($socialProviders->flags()))
@if ($social)
    <div class="mt-4 flex flex-col gap-2" role="group" aria-label="Logowanie przez zewnętrznego dostawcę">
        @isset($social['google'])
            <x-button href="{{ route('social.redirect', 'google') }}" variant="secondary" class="min-h-11">Kontynuuj z Google</x-button>
        @endisset
        @isset($social['apple'])
            <x-button href="{{ route('social.redirect', 'apple') }}" variant="secondary" class="min-h-11">Zaloguj się przez Apple</x-button>
        @endisset
    </div>
@endif
