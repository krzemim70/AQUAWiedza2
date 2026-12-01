<?php

use App\Domain\Advisor\Actions\ExportCreatorBundle;
use App\Domain\KnowledgeBase\Actions\AddDecoration;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\Settings\SettingKey;
use App\Domain\Shops\Actions\PublishOffer;
use App\Domain\Shops\Actions\SaveOffer;
use App\Domain\Shops\Contracts\PublicOffers;
use App\Domain\Shops\Data\OfferData;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

it('imports licensed local assets atomically and versions changes to credits and files', function () {
    Storage::fake('local');
    $disk = Storage::fake('public');
    $package = kbPackage();
    app(ImportPackage::class)->handle($package);
    $disk->put('creator/fauna.webp', 'test');
    $manifest = $package.'/assets.json';
    $write = fn (array $rows) => file_put_contents($manifest, json_encode(['assets' => $rows], JSON_THROW_ON_ERROR));
    $row = [
        'id' => 'FN0001', 'kind' => 'alpha', 'path' => 'creator/fauna.webp', 'scale_cm' => 3.5,
        'licence' => 'cc_by_4', 'attribution_required' => true, 'author' => 'Redakcja', 'source' => 'Archiwum testowe',
        'verified' => true, 'modification' => true, 'publication' => true, 'frame_export' => true,
    ];
    $run = fn () => $this->artisan('kb:assets-import', ['manifest' => $manifest]);
    foreach ([
        ['licence' => ''], ['licence' => 'CC BY-NC'], ['attribution_required' => false], ['publication' => false],
        ['verified' => false], ['path' => '//outside.example/file.webp'], ['path' => 'creator/../file.webp'],
        ['kind' => 'glb'], ['path' => 'creator/missing.webp'],
    ] as $invalid) {
        $write([$row, array_replace($row, ['id' => 'FN0002'], $invalid)]);
        $run()->assertFailed();
        expect(DB::table('asset_provenance')->count())->toBe(0);
    }

    $export = app(ExportCreatorBundle::class);
    $before = $export->version();
    $write([$row]);
    $run()->assertSuccessful();
    $version = $export->version();
    expect($version)->not->toBe($before);
    $run()->assertSuccessful();
    expect($export->version())->toBe($version);
    $bundle = json_decode(json_encode($export->handle(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    $asset = $bundle['assets']['FN0001']['alpha'];
    expect($asset['author'])->toBe('Redakcja')
        ->and($asset['scaleCm'])->toBe(3.5)
        ->and($asset['url'])->toStartWith('/storage/creator/fauna.webp?v=')
        ->and($asset['attributionRequired'])->toBeTrue();

    $write([array_replace($row, ['author' => 'Inny autor'])]);
    $run()->assertSuccessful();
    expect($export->version())->not->toBe($version);
    $version = $export->version();
    $disk->put('creator/fauna.webp', 'zmiana');
    $run()->assertSuccessful();
    expect($export->version())->not->toBe($version);
});

it('imports decorations and publishes an editorial addition without changing the prior snapshot', function () {
    Storage::fake('local');
    $dir = kbPackage();
    $area = Area::Decorations;
    $import = app(ImportPackage::class);
    $empty = $import->handle($dir)->batch;
    $catalog = app(Catalog::class);
    expect($catalog->snapshot($area))->toBe([]);
    file_put_contents($dir.'/'.$area->file(), "id\trodzaj\tprodukt\nDK0001\tSkały\tPozycja testowa\n");
    $batch = $import->handle($dir)->batch;
    $add = app(AddDecoration::class);
    expect(fn () => $add->handle(aquarist(), 'DK0002', 'Test', 'Korzenie'))->toThrow(AuthorizationException::class);
    $add->handle(User::factory()->admin()->create(), 'DK0002', 'Test', 'Korzenie');
    expect($catalog->snapshot($area, $empty->id))->toBe([])
        ->and($catalog->snapshot($area, $batch->id))->toHaveCount(1)
        ->and(array_column(app(ExportCreatorBundle::class)->handle()['decorations'], 'id'))->toBe(['DK0001', 'DK0002']);
    $this->withoutVite()->get(route('catalog.show', [$area->value, 'DK0002']))->assertOk()->assertSee('Korzenie');

    shopSetting(SettingKey::ShopActivation, ['threshold' => 1, 'offer_limit' => 50]);
    [$shop, $owner, $location] = openShop();
    $offer = app(SaveOffer::class)->handle($owner, $shop, new OfferData($location->id, $area, 'DK0002', '', 1200, now()->subHour(), now()->addDay(), 2));
    app(PublishOffer::class)->handle($owner, $offer);
    expect(app(PublicOffers::class)->forRecords($area, ['DK0002'])['DK0002'][0]->id)->toBe($offer->id);
});
