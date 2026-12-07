@extends('errors.layout', [
    'code' => 429,
    'heading' => 'Zbyt wiele prób',
    'description' => 'Wysłano za dużo żądań w krótkim czasie. Odczekaj chwilę i spróbuj ponownie.',
    'showBack' => true,
])
