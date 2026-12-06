<?php

use App\Domain\Privacy\Data\ConsentChoice;

it('serializes and parses a valid cookie consent choice', function () {
    $choice = new ConsentChoice('1', true, false);
    $raw = $choice->toCookieValue();

    expect($raw)->toBe('{"v":"1","p":true,"m":false}');

    $parsed = ConsentChoice::fromCookieValue($raw, '1');
    expect($parsed)->not->toBeNull()
        ->and($parsed->version)->toBe('1')
        ->and($parsed->personalization)->toBeTrue()
        ->and($parsed->marketing)->toBeFalse();
});

it('rejects missing, malformed, wrong-version or wrong-type cookie values', function (?string $raw) {
    expect(ConsentChoice::fromCookieValue($raw, '1'))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'broken json' => ['{broken'],
    'wrong version' => ['{"v":"2","p":true,"m":true}'],
    'missing flags' => ['{"v":"1","p":true}'],
    'non-bool personalization' => ['{"v":"1","p":1,"m":false}'],
    'non-bool marketing' => ['{"v":"1","p":false,"m":"true"}'],
    'non-string version' => ['{"v":1,"p":false,"m":false}'],
]);
