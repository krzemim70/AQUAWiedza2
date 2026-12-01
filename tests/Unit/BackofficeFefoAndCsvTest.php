<?php

use App\Domain\Shops\Backoffice\DeliveryCsv;
use App\Domain\Shops\Backoffice\FefoAllocator;
use App\Domain\Shops\Backoffice\VatCalculator;
use App\Domain\Shops\Models\StockBatch;
use App\Domain\Shops\Models\VatRate;
use Illuminate\Support\Carbon;

it('calculates net and gross amounts in grosze and parses VAT rates', function () {
    expect(VatCalculator::grossFromNet(1000, VatRate::Rate23))->toBe(1230)
        ->and(VatCalculator::grossFromNet(1000, VatRate::Rate8))->toBe(1080)
        ->and(VatCalculator::grossFromNet(1000, VatRate::Rate5))->toBe(1050)
        ->and(VatCalculator::grossFromNet(1000, VatRate::Exempt))->toBe(1000)
        ->and(VatCalculator::netFromGross(1230, VatRate::Rate23))->toBe(1000)
        ->and(VatCalculator::netFromGross(1080, VatRate::Rate8))->toBe(1000)
        ->and(VatCalculator::parseRate('23%'))->toBe(VatRate::Rate23)
        ->and(VatCalculator::parseRate('8'))->toBe(VatRate::Rate8)
        ->and(VatCalculator::parseRate(' 5% '))->toBe(VatRate::Rate5)
        ->and(VatCalculator::parseRate('ZW'))->toBe(VatRate::Exempt)
        ->and(VatCalculator::parseRate('19'))->toBeNull();
});

it('sorts and allocates batches in strict FEFO order with optional exclusion of expired batches', function () {
    $now = Carbon::parse('2026-06-15 12:00:00', 'UTC');

    $makeBatch = static function (int $id, ?string $expiresAt, string $receivedAt, int $sellable, int $netGrosze): StockBatch {
        $batch = new StockBatch;
        $batch->forceFill([
            'id' => $id,
            'batch_code' => "LOT-{$id}",
            'received_at' => Carbon::parse($receivedAt, 'UTC'),
            'expires_at' => $expiresAt !== null ? Carbon::parse($expiresAt, 'UTC') : null,
            'remaining_sellable_qty' => $sellable,
            'remaining_quarantine_qty' => 0,
            'unit_cost_net_grosze' => $netGrosze,
            'unit_cost_gross_grosze' => $netGrosze,
        ]);

        return $batch;
    };

    $noExpiry = $makeBatch(1, null, '2026-05-01 08:00:00', 4, 300);
    $laterExpiry = $makeBatch(2, '2026-09-01', '2026-05-10 08:00:00', 5, 500);
    $expired = $makeBatch(3, '2026-06-01', '2026-05-15 08:00:00', 2, 400);
    $soonExpiry = $makeBatch(4, '2026-07-01', '2026-05-20 08:00:00', 3, 450);

    $sorted = FefoAllocator::sort([$noExpiry, $laterExpiry, $expired, $soonExpiry]);
    expect(array_map(static fn (StockBatch $b): int => $b->id, $sorted))->toBe([3, 4, 2, 1]);

    // Z pominięciem przeterminowanych (np. sprzedaż): najpierw 4 (3 szt. * 450), potem 2 (2 szt. * 500)
    $forSale = FefoAllocator::allocate(
        batches: [$noExpiry, $laterExpiry, $expired, $soonExpiry],
        qty: 5,
        pool: 'sellable',
        includeExpired: false,
        at: $now,
    );
    expect($forSale['allocated_from_batches'])->toBe(5)
        ->and($forSale['unallocated'])->toBe(0)
        ->and($forSale['total_cost_net_grosze'])->toBe(3 * 450 + 2 * 500)
        ->and(array_map(static fn (array $a): ?int => $a['batch_id'], $forSale['allocations']))->toBe([4, 2]);

    // Z uwzględnieniem przeterminowanych (np. strata / utylizacja): najpierw 3 (2 * 400), potem 4 (3 * 450)
    $forLoss = FefoAllocator::allocate(
        batches: [$noExpiry, $laterExpiry, $expired, $soonExpiry],
        qty: 5,
        pool: 'sellable',
        includeExpired: true,
        at: $now,
    );
    expect($forLoss['total_cost_net_grosze'])->toBe(2 * 400 + 3 * 450)
        ->and(array_map(static fn (array $a): ?int => $a['batch_id'], $forLoss['allocations']))->toBe([3, 4]);
});

it('parses delivery CSV in UTF-8 with BOM, Windows-1250 and comma separator, and reports row errors', function () {
    $csv = new DeliveryCsv;

    $templateResult = $csv->parse(DeliveryCsv::template(), 1024 * 1024, 1000, 1000, 10000000);
    expect($templateResult['errors'])->toBe([])
        ->and($templateResult['rows'])->toHaveCount(2)
        ->and($templateResult['rows'][0]->catalogId)->toBe('FN0001')
        ->and($templateResult['rows'][0]->toQuarantine)->toBeTrue()
        ->and($templateResult['rows'][0]->originDocRef)->toBe('PLW/2026/104')
        ->and($templateResult['rows'][0]->unitCostNetGrosze)->toBe(320)
        ->and($templateResult['rows'][1]->ean)->toBe('5901234567893')
        ->and($templateResult['rows'][1]->expiresAt)->toBe('2027-03-31')
        ->and($templateResult['rows'][1]->toQuarantine)->toBeFalse();

    $utf8Bom = "\xEF\xBB\xBFnazwa,ilosc,cena_zakupu_netto,vat,kwarantanna\n\"Korzeń Red Moor\",5,12.50,23,nie\n";
    $bomParsed = $csv->parse($utf8Bom, 1024 * 1024, 1000, 1000, 10000000);
    expect($bomParsed['separator'])->toBe(',')
        ->and($bomParsed['errors'])->toBe([])
        ->and($bomParsed['rows'][0]->name)->toBe('Korzeń Red Moor')
        ->and($bomParsed['rows'][0]->unitCostNetGrosze)->toBe(1250);

    $win1250 = iconv('UTF-8', 'Windows-1250', "nazwa;ilosc;cena_zakupu_netto;vat;kwarantanna\nŻabienica amazońska;10;6,40;8;tak\n");
    expect($win1250)->not->toBeFalse();
    $winParsed = $csv->parse((string) $win1250, 1024 * 1024, 1000, 1000, 10000000);
    expect($winParsed['encoding'])->toBe('Windows-1250')
        ->and($winParsed['errors'])->toBe([])
        ->and($winParsed['rows'][0]->name)->toBe('Żabienica amazońska')
        ->and($winParsed['rows'][0]->vatRate)->toBe(VatRate::Rate8)
        ->and($winParsed['rows'][0]->toQuarantine)->toBeTrue();

    $invalidRows = "kod_ean;nazwa;ilosc;cena_zakupu_netto;vat;data_waznosci;kwarantanna\n123;Błąd;0;abc;99;2026-99-99;moze\n";
    $invalidParsed = $csv->parse($invalidRows, 1024 * 1024, 1000, 1000, 10000000);
    expect($invalidParsed['rows'])->toBe([])
        ->and($invalidParsed['errors'])->toHaveKey(2)
        ->and(count($invalidParsed['errors'][2]))->toBeGreaterThanOrEqual(5);

    expect(fn () => $csv->parse("nazwa;ilosc\nTest;1\n", 1024 * 1024, 1000, 1000, 10000000))
        ->toThrow(InvalidArgumentException::class);
});
