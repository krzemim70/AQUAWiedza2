<?php

use App\Domain\KnowledgeBase\TextNormalizer;

it('normalizes numeric ranges with en-dash or em-dash to a hyphen without spaces', function (string $input, string $expected) {
    expect(TextNormalizer::normalize($input))->toBe($expected);
})->with([
    'prosty zakres liczb' => ["10\u{2013}20", '10-20'],
    'zakres ze spacjami' => ["10 \u{2013} 20", '10-20'],
    'zakres z pauzą' => ["10\u{2014}20", '10-20'],
    'zakres z jednostką twardości' => ["GH 2\u{2013}10°dGH", 'GH 2-10°dGH'],
    'zakres dziesiętny z przecinkiem' => ["5,5\u{2013}7", '5,5-7'],
    'zakres pH' => ["pH 7,0\u{2013}8,5", 'pH 7,0-8,5'],
    'zakres z jednostką przy obu liczbach' => ["20°C \u{2013} 25°C", '20°C-25°C'],
    'zakres z kropką w nazwie produktu' => ["pH Test 6.0\u{2013}7.6", 'pH Test 6.0-7.6'],
]);

it('normalizes spaced dashes for parentheticals and sources without duplicating commas', function (string $input, string $expected) {
    expect(TextNormalizer::normalize($input))->toBe($expected);
})->with([
    'wtrącenie pojedyncze' => ["Sama zgodność nie wystarcza \u{2014} równie ważna jest woda.", 'Sama zgodność nie wystarcza, równie ważna jest woda.'],
    'wtrącenie obustronne' => ["Gupik \u{2014} przy stabilnej wodzie \u{2014} jest łatwy.", 'Gupik, przy stabilnej wodzie, jest łatwy.'],
    'półpauza ze spacjami po jednostce przed słowem' => ["Podłoże JBL Manado 10 l \u{2013} lekkie, porowate.", 'Podłoże JBL Manado 10 l, lekkie, porowate.'],
    'oddzielenie źródła od opisu' => ["Źródła: materiały użytkownika \u{2014} BAZA RYB; FishBase \u{2014} Poecilia reticulata", 'Źródła: materiały użytkownika, BAZA RYB; FishBase, Poecilia reticulata'],
    'pauza na końcu zdania' => ["Uwaga \u{2014}", 'Uwaga'],
    'pauza przed kropką' => ["Uwaga \u{2014}.", 'Uwaga.'],
    'pauza ze spacją przed kropką' => ["Uwaga \u{2014} .", 'Uwaga.'],
    'przecinek przed pauzą' => ["Tak, \u{2014} ale ostrożnie.", 'Tak, ale ostrożnie.'],
    'przecinek po pauzie' => ["Tak \u{2014}, ale ostrożnie.", 'Tak, ale ostrożnie.'],
    'przecinki po obu stronach pauzy' => ["Tak, \u{2014}, ale ostrożnie.", 'Tak, ale ostrożnie.'],
    'przecinek przed pauzą i kropką' => ["Tak, \u{2014}.", 'Tak.'],
]);

it('replaces remaining dashes with a hyphen and leaves text without dashes unchanged', function (string $input, string $expected) {
    expect(TextNormalizer::normalize($input))->toBe($expected);
})->with([
    'złożenie wyrazowe z półpauzą' => ["czarno\u{2013}biały", 'czarno-biały'],
    'złożenie wyrazowe z pauzą' => ["low\u{2014}tech", 'low-tech'],
    'myślnik na początku linii' => ["\u{2014} pozycja listy", '- pozycja listy'],
    'tekst ze zwykłymi łącznikami bez zmian' => ['Małe (40L - 100L), Woda obojętna (6.8 - 7.5), low-tech.', 'Małe (40L - 100L), Woda obojętna (6.8 - 7.5), low-tech.'],
    'pusty tekst bez zmian' => ['', ''],
]);
