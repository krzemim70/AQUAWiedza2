<?php

use App\Domain\Advisor\Actions\ExportCreatorBundle;
use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\KnowledgeBase\Actions\ReviewSimulationFact;
use App\Domain\KnowledgeBase\Actions\SaveSimulationFact;
use App\Domain\KnowledgeBase\Contracts\Catalog;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\Photo;
use App\Domain\Settings\ChangeSetting;
use App\Domain\Settings\ChangeSettingData;
use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Http\Controllers\CreatorBundleController;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Storage::fake('local');
});

it('serves an immutable JSON bundle without long article descriptions and under 250 KB', function () {
    shopSetting(SettingKey::CreatorSimulation, false);
    app(ImportPackage::class)->handle(kbPackage());

    $bundle = app(CreatorBundle::class);
    $version = $bundle->currentVersion();

    expect($version)->not->toBe('empty')
        ->and(Storage::disk('local')->exists($bundle->path($version)))->toBeTrue();

    $response = $this->get(route('creator.bundle', ['version' => $version]));

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json; charset=UTF-8');

    $cacheControl = (string) $response->headers->get('Cache-Control');
    expect($cacheControl)->toContain('public', 'max-age=31536000', 'immutable');

    $raw = (string) $response->getContent();
    expect(strlen($raw))->toBeLessThan(250 * 1024)
        ->and($raw)->not->toContain('to jedna z najbardziej znanych ryb słodkowodnych utrzymywanych w akwariach');

    $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    expect($data['version'])->toBe($version)
        ->and($data['fauna'])->toHaveCount(200)
        ->and($data['flora'])->toHaveCount(194)
        ->and($data['equipment'])->toHaveCount(108)
        ->and($data['care'])->toHaveCount(110)
        ->and($data['fauna'][0])->not->toHaveKey('description');
});

it('changes version on CompatSeverity update, removes old bundle file and redirects 302 from old URL', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $bundle = app(CreatorBundle::class);
    $oldVersion = $bundle->currentVersion();
    expect(Storage::disk('local')->exists($bundle->path($oldVersion)))->toBeTrue();

    $admin = User::factory()->create(['is_admin' => true]);
    $severity = SettingKey::CompatSeverity->default();
    $severity['temperature_pair'] = 'conflict';

    app(ChangeSetting::class)->handle(new ChangeSettingData(
        $admin,
        SettingKey::CompatSeverity,
        $severity,
        'Zmiana testowa ważności temperatury',
    ));

    $newVersion = $bundle->currentVersion();
    expect($newVersion)->not->toBe($oldVersion)
        ->and(Storage::disk('local')->exists($bundle->path($newVersion)))->toBeTrue()
        ->and(Storage::disk('local')->exists($bundle->path($oldVersion)))->toBeFalse();

    $redirect = $this->get(route('creator.bundle', ['version' => $oldVersion]));
    $redirect->assertRedirect(route('creator.bundle', ['version' => $newVersion]));
    expect((string) $redirect->headers->get('Cache-Control'))->toContain('no-store');

    $this->get(route('creator.bundle', ['version' => $newVersion]))
        ->assertOk()
        ->assertJsonPath('rules.compatSeverity.temperature_pair', 'conflict');
});

it('serves an empty bundle when no active catalog batch exists', function () {
    $bundle = app(CreatorBundle::class);

    expect($bundle->currentVersion())->toBe('empty-simulation');

    $this->get(route('creator.bundle', ['version' => 'empty-simulation']))
        ->assertOk()
        ->assertJsonPath('version', 'empty-simulation')
        ->assertJsonPath('batchId', null)
        ->assertJsonPath('simulationFacts', [])
        ->assertJsonPath('fauna', [])
        ->assertJsonPath('flora', [])
        ->assertJsonPath('equipment', [])
        ->assertJsonPath('care', []);

    shopSetting(SettingKey::CreatorSimulation, false);

    expect($bundle->currentVersion())->toBe('empty');

    $this->get(route('creator.bundle', ['version' => 'empty']))
        ->assertOk()
        ->assertJsonPath('version', 'empty')
        ->assertJsonMissingPath('simulationFacts');
});

it('redirects even when the old contents were read before another request disabled simulation', function () {
    shopSetting(SettingKey::CreatorSimulation, true);
    $publisher = app(CreatorBundle::class);
    $oldVersion = $publisher->ensureBuilt()['version'];
    expect($oldVersion)->toBe('empty-simulation');

    $admin = User::factory()->create(['is_admin' => true]);
    $readerSettings = new Settings;
    $exporter = app()->makeWith(ExportCreatorBundle::class, ['settings' => $readerSettings]);
    $reader = Mockery::mock(CreatorBundle::class, [$exporter, $readerSettings])->makePartial();
    $disableSimulation = function () use ($admin, $oldVersion, $publisher, $readerSettings): ?string {
        $contents = $publisher->contents($oldVersion);
        expect($contents)->toContain('"simulationFacts"');
        app(ChangeSetting::class)->handle(new ChangeSettingData(
            $admin,
            SettingKey::CreatorSimulation,
            false,
            'Wyłączenie projekcji w teście publikacji',
        ));

        expect($readerSettings->get(SettingKey::CreatorSimulation))->toBeTrue();

        return $contents;
    };
    $reader->shouldReceive('contents')->with($oldVersion)
        ->andReturnUsing($disableSimulation, fn () => $publisher->contents($oldVersion));

    $redirect = (new CreatorBundleController)($oldVersion, $reader, $readerSettings);
    $newUrl = route('creator.bundle', ['version' => 'empty']);
    TestResponse::fromBaseResponse($redirect)->assertRedirect($newUrl);
    expect((string) $redirect->headers->get('Cache-Control'))->toContain('no-store');

    $this->get($newUrl)
        ->assertOk()
        ->assertJsonPath('version', 'empty')
        ->assertJsonMissingPath('simulationFacts');
});

it('refreshes settings under the publication lock before rebuilding with a stale reader', function () {
    shopSetting(SettingKey::CreatorSimulation, true);
    $readerSettings = new Settings;
    $exporter = app()->makeWith(ExportCreatorBundle::class, ['settings' => $readerSettings]);
    $reader = new CreatorBundle($exporter, $readerSettings);
    expect($reader->currentVersion())->toBe('empty-simulation');

    app(ChangeSetting::class)->handle(new ChangeSettingData(
        User::factory()->create(['is_admin' => true]),
        SettingKey::CreatorSimulation,
        false,
        'Wyłączenie symulacji przed ponowną publikacją',
    ));
    expect($readerSettings->get(SettingKey::CreatorSimulation))->toBeTrue()
        ->and($reader->rebuild()['version'])->toBe('empty')
        ->and($reader->contents('empty-simulation'))->toBeNull();
});

it('redirects when a fact is withdrawn after reading the bundle with simulation still enabled', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::CreatorSimulation, true);
    $admin = User::factory()->create(['is_admin' => true]);
    $review = app(ReviewSimulationFact::class);
    $fact = app(SaveSimulationFact::class)->handle($admin, [
        'batch_id' => app(Catalog::class)->activeBatchId(),
        'feature' => 'maturation',
        'period' => 'threeMonths',
        'stage' => 'Etap pomiarowy',
        'conditions' => '{"ammonia_mg_l":0,"nitrite_mg_l":0}',
        'initial' => '{"stage":"start"}',
        'source_ref' => 'Publikacja testowa',
        'evidence_quote' => 'Cytat potwierdzający etap pomiarowy.',
    ]);
    $fact = $review->handle($admin, $fact, true, $fact->revision);

    $publisher = app(CreatorBundle::class);
    $old = $publisher->ensureBuilt();

    $reader = Mockery::mock(CreatorBundle::class, [app(ExportCreatorBundle::class), app(Settings::class)])->makePartial();
    $reader->shouldReceive('contents')->once()->with($old['version'])
        ->andReturnUsing(function () use ($review, $admin, $fact, $publisher, $old): ?string {
            $contents = $publisher->contents($old['version']);
            expect($contents)->toContain('Cytat potwierdzający etap pomiarowy.');
            $review->handle($admin, $fact, false, $fact->revision);

            return $contents;
        });
    app()->instance(CreatorBundle::class, $reader);

    $response = $this->get($old['url']);
    $newVersion = $publisher->currentVersion();
    expect($newVersion)->not->toBe($old['version']);
    $newUrl = route('creator.bundle', ['version' => $newVersion]);
    $response->assertRedirect($newUrl)->assertHeader('Cache-Control', 'no-store, private');

    app()->instance(CreatorBundle::class, $publisher);
    $this->get($newUrl)->assertOk()->assertJsonPath('simulationFacts', []);
});

it('updates content signature and includes thumbnail when a photo is verified', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $bundle = app(CreatorBundle::class);
    $before = $bundle->currentVersion();

    $photo = Photo::query()
        ->whereNotNull('url')
        ->whereHas('record', fn ($q) => $q->where('area', Area::Fauna->value))
        ->firstOrFail();
    $photo->update(['verified' => true, 'verified_at' => now()]);

    $after = $bundle->currentVersion();
    expect($after)->not->toBe($before);

    $payload = $this->get(route('creator.bundle', ['version' => $after]))->assertOk()->json();
    $thumbs = array_filter(array_column($payload['fauna'], 'thumb'));
    expect($thumbs)->not->toBeEmpty();
});
