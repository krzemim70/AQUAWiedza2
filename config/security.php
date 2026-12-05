<?php

return [
    'csp' => [
        // Domyślnie false (Content-Security-Policy-Report-Only); true przełącza na tryb egzekwujący Content-Security-Policy.
        'enforce' => (bool) env('CSP_ENFORCE', false),
        'report_uri' => '/csp-raport',
    ],
];
