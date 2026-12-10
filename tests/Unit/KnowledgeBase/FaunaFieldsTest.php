<?php

use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\RecordSpecValidator;

it('validates additional fauna fields', function () {
    $valid = RecordSpecValidator::validateAttributes(Area::Fauna, [
        'litraz_min' => '54',
        'wielkosc_cm' => '3.5',
        'grupa_min' => '8',
        'dieta' => 'wszystkozerny',
    ]);

    expect($valid['errors'])->toBe([])
        ->and($valid['attributes'])->toEqual([
            'litraz_min' => 54.0,
            'wielkosc_cm' => 3.5,
            'grupa_min' => 8,
            'dieta' => 'wszystkozerny',
        ]);

    $invalid = RecordSpecValidator::validateAttributes(Area::Fauna, [
        'litraz_min' => '0',
        'wielkosc_cm' => '-1',
        'grupa_min' => '1.5',
        'dieta' => 'nieznana',
    ]);

    expect($invalid['errors'])->toHaveKeys([
        'attributes.litraz_min',
        'attributes.wielkosc_cm',
        'attributes.grupa_min',
        'attributes.dieta',
    ]);
});
