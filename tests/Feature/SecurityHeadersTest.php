<?php

it('allows same-origin camera access in Permissions-Policy while keeping microphone and geolocation disabled', function () {
    $this->get('/')
        ->assertOk()
        ->assertHeader('Permissions-Policy', 'camera=(self), microphone=(), geolocation=()')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
});
