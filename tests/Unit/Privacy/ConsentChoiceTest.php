<?php

use App\Domain\Privacy\Data\ConsentChoice;

it('serializes and parses a valid cookie consent choice', function () {
    $choice = new ConsentChoice('1', true, false);
    $raw = $choice->toCookieValue();

    expect($raw)->toBe('{"v":"1","p":true,"m":false,"s":false}');

    $parsed = ConsentChoice::fromCookieValue($raw, '1');
    expect($parsed)->not->toBeNull()
        ->and($parsed->version)->toBe('1')
        ->and($parsed->personalization)->toBeTrue()
        ->and($parsed->marketing)->toBeFalse()
        ->and($parsed->statistics)->toBeFalse();
});

it('rejects missing, malformed, wrong-version or wrong-type cookie values', function (?string $raw) {
    expect(ConsentChoice::fromCookieValue($raw, '1'))->toBeNull();
})->with([
    'null' => [null],
    'empty' => [''],
    'broken json' => ['{broken'],
    'wrong version' => ['{"v":"2","p":true,"m":true,"s":false}'],
    'missing flags' => ['{"v":"1","p":true}'],
    'non-bool personalization' => ['{"v":"1","p":1,"m":false,"s":false}'],
    'non-bool marketing' => ['{"v":"1","p":false,"m":"true","s":false}'],
    'non-string version' => ['{"v":1,"p":false,"m":false,"s":false}'],
    'missing statistics' => ['{"v":"1","p":true,"m":false}'],
    'non-bool statistics' => ['{"v":"1","p":true,"m":false,"s":1}'],
]);

it('preserves a statistics choice', function () {
    $choice = new ConsentChoice('2', false, false, true);

    expect(ConsentChoice::fromCookieValue($choice->toCookieValue(), '2')?->statistics)->toBeTrue();
});
