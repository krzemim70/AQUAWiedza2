<?php

it('renders both offline and server-unavailable messages on the offline page', function () {
    $response = $this->get(route('pwa.offline'));

    $response->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('Brak połączenia z internetem', false)
        ->assertSee('Serwis chwilowo nie odpowiada. Spróbuj ponownie za chwilę.', false)
        ->assertSee('Spróbuj ponownie', false)
        ->assertSee('navigator.onLine === false', false)
        ->assertSee('window.location.reload()', false);
});
