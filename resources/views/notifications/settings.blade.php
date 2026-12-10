@extends('layouts.public')

@section('title', 'Powiadomienia | Moje konto')

@section('content')
<div class="mx-auto max-w-3xl space-y-6">
    <div class="page-hero">
        <x-button variant="secondary" :href="route('account')" class="mb-6">
            <x-heroicon-o-arrow-left class="size-4" aria-hidden="true" /> Moje konto
        </x-button>
        <h1>Powiadomienia</h1>
    </div>

    <div aria-live="polite">
        @if (session('status'))
            <x-alert type="success" role="status">{{ session('status') }}</x-alert>
        @endif
    </div>

    <x-card>
        @include('account._notifications', [
            'settings' => $settings,
            'canManageNotifications' => $canManageNotifications,
            'redirectTo' => 'notifications',
        ])
    </x-card>
</div>
@endsection
