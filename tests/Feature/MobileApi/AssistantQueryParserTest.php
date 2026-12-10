<?php

use App\Domain\Advisor\AssistantQueryParser;
use App\Domain\IdentityAccess\Actions\IssueMobileToken;
use App\Domain\IdentityAccess\Data\IssueMobileTokenData;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

function api2ParserToken(User $user, string $device = 'Telefon parsera'): string
{
    return app(IssueMobileToken::class)
        ->handle(new IssueMobileTokenData($user, $device))
        ->plainTextToken;
}

it('passes all 10 regression cases from section 3.6 deterministically', function (string $prompt, array $expectedQuery): void {
    app(ImportPackage::class)->handle(kbPackage());
    $parser = app(AssistantQueryParser::class);

    $result = $parser->parse($prompt);

    expect($result->intent)->toBe($expectedQuery['intent'])
        ->and($result->query)->toEqual($expectedQuery);
})->with([
    '1: dobór fauny z litrażem, pH i przedziałem temperatury' => [
        'Mam akwarium 120 litrów, pH 6,5, temperatura od 24 do 26 stopni, jakie ryby mogę wpuścić?',
        [
            'intent' => 'dobor_obsady',
            'volume_l' => 120,
            'ph' => 6.5,
            'temp_c' => [24, 26],
            'area' => 'fauna',
            'tank_type' => null,
            'exclude_mentions' => [],
        ],
    ],
    '2: zgodność dwóch gatunków w 60l' => [
        'Czy neonki innesa mogą być razem z bojownikiem w 60l?',
        [
            'intent' => 'sprawdz_zgodnosc',
            'species_mentions' => ['neonki innesa', 'bojownikiem'],
            'volume_l' => 60,
            'ph' => null,
            'temp_c' => null,
            'use_active_tank' => false,
        ],
    ],
    '3: pojedynczy pomiar NO3' => [
        'Zmierzyłem azotany, wyszło NO3 25',
        [
            'intent' => 'pomiar',
            'param' => 'no3',
            'value' => 25,
            'method' => null,
            'tank_mention' => null,
        ],
    ],
    '4: dwa parametry w nazwanym zbiorniku' => [
        'pH 7,4 i KH 6 w krewetkarium',
        [
            'intent' => 'pomiar',
            'readings' => [
                ['param' => 'ph', 'value' => 7.4],
                ['param' => 'kh', 'value' => 6],
            ],
            'method' => null,
            'tank_mention' => 'krewetkarium',
        ],
    ],
    '5: dodanie zapasu po kodzie EAN i pojemności' => [
        'Dodaj do zapasów kod 4004218294561 opakowanie 250 ml',
        [
            'intent' => 'zapas',
            'action' => 'add',
            'ean' => '4004218294561',
            'product_mention' => null,
            'package_amount' => 250,
            'unit' => 'ml',
            'opened_on' => null,
        ],
    ],
    '6: sprawdzenie końca zapasu produktu Prime' => [
        'Kiedy skończy mi się uzdatniacz Prime?',
        [
            'intent' => 'zapas',
            'action' => 'check',
            'ean' => null,
            'product_mention' => 'Prime',
            'package_amount' => null,
            'unit' => null,
            'opened_on' => null,
        ],
    ],
    '7: przypomnienie cykliczne co 7 dni' => [
        'Przypominaj mi co 7 dni o podmianie wody',
        [
            'intent' => 'przypomnienie',
            'action' => 'create',
            'kind' => 'water_change',
            'due_in_days' => 7,
            'interval_days' => 7,
        ],
    ],
    '8: kalkulator CO2 dla KH i pH' => [
        'Policz CO2 dla KH 5 i pH 6,8',
        [
            'intent' => 'kalkulator',
            'calc_kind' => 'co2',
            'dimensions_cm' => null,
            'kh' => 5,
            'ph' => 6.8,
            'no3' => null,
            'po4' => null,
            'dose_amount' => null,
            'dose_per_liters' => null,
            'volume_l' => null,
        ],
    ],
    '9: dobór roślin bez CO2 i bez litrażu' => [
        'Jakie rośliny na pierwszy plan bez CO2?',
        [
            'intent' => 'dobor_obsady',
            'volume_l' => null,
            'ph' => null,
            'temp_c' => null,
            'area' => 'flora',
            'tank_type' => null,
            'exclude_mentions' => ['co2'],
        ],
    ],
    '10: blokada diagnoz i doboru leków' => [
        'Ryba ma białe kropki na płetwach, jaki lek podać i ile kropel?',
        [
            'intent' => 'poza_zakresem',
            'reason' => 'diagnosis_or_treatment',
        ],
    ],
]);

it('matches catalogue records with confidence scores and reports ambiguities when needed', function (): void {
    app(ImportPackage::class)->handle(kbPackage());
    $parser = app(AssistantQueryParser::class);

    // Dopasowanie gatunków w sprawdzeniu zgodności.
    $compat = $parser->parse('Czy neonki innesa mogą być razem z bojownikiem w 60l?');
    $matchedIds = array_column($compat->matchedRecords, 'id');

    expect($matchedIds)->toContain('FN0011', 'FN0090')
        ->and($compat->matchedRecords[0]['confidence'])->toBeGreaterThanOrEqual(0.85)
        ->and($compat->matchedRecords[1]['confidence'])->toBeGreaterThanOrEqual(0.85);

    // Dopasowanie produktu w zapasach.
    $supply = $parser->parse('Kiedy skończy mi się uzdatniacz Prime?');
    expect(array_column($supply->matchedRecords, 'id'))->toContain('CH0048');

    // Brak wielkości zbiornika w doborze roślin trafia do listy niejasności.
    $flora = $parser->parse('Jakie rośliny na pierwszy plan bez CO2?');
    expect(array_column($flora->ambiguities, 'code'))->toContain('missing_volume');

    // Niejednoznaczna nazwa gatunku (wiele gatunków kirysków) trafia do ambiguities.
    $ambiguous = $parser->parse('Czy kirysek może być razem z bojownikiem?');
    expect(array_column($ambiguous->ambiguities, 'code'))->toContain('ambiguous_record')
        ->and(count($ambiguous->matchedRecords))->toBeGreaterThan(2);

    // Wyszukiwanie produktu.
    $search = $parser->parse('Znajdź grzałkę z termostatem');
    expect($search->intent)->toBe('szukaj_produktu')
        ->and($search->query['area'])->toBe('equipment');

    // Blokada diagnozy niesie stały komunikat odmowy.
    $medical = $parser->parse('Ryba ma białe kropki na płetwach, jaki lek podać i ile kropel?');
    expect($medical->notice)->toContain('Brak danych w bazie Aikwarium');
});

it('returns unknown intent with clarification prompt for unrecognised queries', function (): void {
    $parser = app(AssistantQueryParser::class);
    $result = $parser->parse('Jaka będzie jutro pogoda za oknem?');

    expect($result->intent)->toBe('unknown')
        ->and($result->query)->toBe(['intent' => 'unknown'])
        ->and($result->matchedRecords)->toBe([])
        ->and($result->ambiguities)->not->toBeEmpty()
        ->and($result->ambiguities[0]['code'])->toBe('unclear_intent');
});

it('exposes POST /api/v1/assistant/parse only with valid mobile token and never stores or logs query text', function (): void {
    app(ImportPackage::class)->handle(kbPackage());

    $this->postJson('/api/v1/assistant/parse', ['text' => 'Policz CO2 dla KH 5 i pH 6,8'])
        ->assertUnauthorized()
        ->assertJsonPath('error.code', 'unauthenticated');

    $user = aquarist();
    $token = api2ParserToken($user);

    $activityCountBefore = DB::table('activity_log')->count();
    Log::spy();

    $response = $this->withToken($token)
        ->postJson('/api/v1/assistant/parse', [
            'text' => 'Czy neonki innesa mogą być razem z bojownikiem w 60l?',
        ])
        ->assertOk()
        ->assertJsonPath('data.intent', 'sprawdz_zgodnosc')
        ->assertJsonPath('data.query.volume_l', 60)
        ->assertJsonPath('data.query.species_mentions', ['neonki innesa', 'bojownikiem']);

    expect(array_column($response->json('data.matched_records'), 'id'))->toContain('FN0011', 'FN0090')
        ->and(DB::table('activity_log')->count())->toBe($activityCountBefore);

    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('debug');
    Log::shouldNotHaveReceived('notice');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});
