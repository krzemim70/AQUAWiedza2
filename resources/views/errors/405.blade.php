@extends('errors.layout', [
    'code' => 405,
    'heading' => 'Nie można wykonać tej akcji',
    'description' => 'Ten adres nie obsługuje takiego sposobu wywołania. Wróć na poprzednią stronę lub przejdź na stronę główną.',
    'showBack' => true,
])
