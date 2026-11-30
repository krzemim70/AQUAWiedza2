<?php

return [
    // Staging i lokalnie: false (noindex + robots Disallow: /). Produkcja: true, chyba że APP_INDEXABLE ją nadpisze.
    'indexable' => (bool) env('APP_INDEXABLE', env('APP_ENV') === 'production'),

    // Domyślny obraz Open Graph, gdy strona nie ma własnego zdjęcia (zdjęcie z hero).
    'default_image' => 'images/aikwarium-akwarium-1600.jpg',
];
