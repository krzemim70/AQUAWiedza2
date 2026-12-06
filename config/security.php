<?php

return [
    'csp' => [
        // Domyślnie false (Content-Security-Policy-Report-Only); true przełącza na tryb egzekwujący Content-Security-Policy.
        'enforce' => (bool) env('CSP_ENFORCE', false),
        'report_uri' => '/csp-raport',
        // Trasy, na których nigdy nie dopisujemy zewnętrznych hostów CSP (strefy prywatne, auth, koszyk, zamówienia, płatności, panele).
        'no_external_paths' => [
            'moje-konto', 'moje-konto/*',
            'moje-akwarium', 'moje-akwarium/*',
            'koszyk', 'koszyk/*',
            'zamowienia', 'zamowienia/*',
            'platnosci', 'platnosci/*',
            'platnosc', 'platnosc/*',
            'webhooki/platnosci/*',
            'zgody', 'zgody/*',
            'admin', 'admin/*',
            'panel-sklepu', 'panel-sklepu/*',
            'doradca/moj-zbiornik', 'doradca/moj-zbiornik/*',
            'doradca/kreator', 'doradca/kreator/*',
            'logowanie', 'logowanie/*',
            'wyloguj',
            'rejestracja', 'rejestracja/*',
            'haslo', 'haslo/*',
            'weryfikacja', 'weryfikacja/*',
        ],
    ],
];
