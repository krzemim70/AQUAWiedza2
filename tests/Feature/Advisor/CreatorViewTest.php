<?php

use App\Domain\Advisor\CreatorBundle;
use App\Domain\KnowledgeBase\Actions\ImportPackage;
use App\Domain\Settings\SettingKey;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->withoutVite();
});

it('serves /kreator-akwarium publicly for guests and logged-in users with SEO meta, bundle preload and zero shop offer queries', function () {
    app(ImportPackage::class)->handle(kbPackage());
    [$shop, $owner, $location] = openShop();
    publishedOffer($owner, $shop, $location, 'FN0001');

    $bundleUrl = app(CreatorBundle::class)->ensureBuilt()['url'];
    $openingImage = is_file(public_path('creator-materials/kadr-startowy.webp'))
        ? '/creator-materials/kadr-startowy.webp'
        : '/creator-materials/kadr-startowy.jpg';

    DB::flushQueryLog();
    DB::enableQueryLog();
    $guest = $this->get(route('creator.show'));
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $guest->assertOk()
        ->assertSee('<meta name="description"', false)
        ->assertSee('<meta property="og:image" content="'.url('/creator-materials/kadr-startowy.jpg').'">', false)
        ->assertSee('<link rel="preload" href="'.e(asset(ltrim($openingImage, '/'))).'" as="image" fetchpriority="high">', false)
        ->assertSee('id="creator-opening"', false);

    foreach ($queries as $sql) {
        expect($sql)->not->toContain('shop_offers')
            ->and($sql)->not->toContain('locations');
    }

    $this->actingAs(aquarist())
        ->get(route('creator.show'))
        ->assertOk()
        ->assertSee('<link rel="preload" href="'.e(asset(ltrim($openingImage, '/'))).'" as="image" fetchpriority="high">', false);

    shopSetting(SettingKey::CreatorStage3d, false);
    $this->get(route('creator.show'))
        ->assertOk()
        ->assertSee('<link rel="preload" href="'.e($bundleUrl).'" as="fetch" crossorigin>', false);
});

it('enables the 3D scene by default and allows disabling it through its versioned setting', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $this->get(route('creator.show'))->assertOk()
        ->assertSee('x-data="creatorStage"', false)
        ->assertSee('Elementy sceny')
        ->assertSee('Wstrzymaj ruch');

    shopSetting(SettingKey::CreatorStage3d, false);
    $this->get(route('creator.show'))->assertOk()->assertDontSee('x-data="creatorStage"', false);
});

it('provides material sources and the fish asset credit independently of the thumbnail in basic 3D', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::CreatorStage3d, true);
    shopSetting(SettingKey::CreatorExtended, false);

    $html = $this->get(route('creator.show'))->assertOk()
        ->assertSee('Źródła materiałów')->assertSee('CC0')
        ->assertDontSee('Narzędzia kreatora')->getContent();

    expect($html)
        ->toContain('x-if="'.e("!scene && item.kind === 'Ryba' && sceneAsset(item.id)?.attributionRequired && !photo?.attributionRequired").'"')
        ->toContain('sceneAsset(item.id).author, sceneAsset(item.id).source')
        ->toContain('href="https://creativecommons.org/licenses/by/4.0/"');
});

it('binds the empty scene description and shopping quantities to the current draft', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::CreatorStage3d, true);
    shopSetting(SettingKey::CreatorExtended, true);

    $this->get(route('creator.show'))->assertOk()
        ->assertSee('x-text="emptySceneLabel"', false)
        ->assertSee('x-text="shoppingQuantityLabel"', false);
});

it('renders empty state with HTTP 200 when no active catalog batch exists', function () {
    $this->get(route('creator.show'))
        ->assertOk()
        ->assertSee('Katalog w przygotowaniu')
        ->assertSee('empty-state');
});

it('labels both equipment hints and connects their evidence in aquarium readiness', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::CreatorStage3d, true);
    shopSetting(SettingKey::CreatorExtended, true);

    $html = $this->get(route('creator.show'))->assertOk()->getContent();
    $document = HTMLDocument::createFromString($html);
    $readiness = $document->querySelector('[aria-label="Gotowość akwarium"]');

    foreach (['heating' => 'Ogrzewanie', 'co2' => 'CO₂'] as $key => $label) {
        $value = $readiness->querySelector('span[x-text^="equipmentResult.hints.'.$key.'.text"]');
        $evidence = $value->parentNode->parentNode->querySelector('details');

        expect($value->parentNode->textContent)->toContain($label)
            ->and($value->getAttribute('x-text'))->toEndWith("?? 'brak danych'")
            ->and($evidence->querySelector('summary')->textContent)->toBe('Dlaczego?')
            ->and($evidence->getAttribute('x-show'))->toBe('equipmentResult.hints.'.$key.'.evidence.length')
            ->and($evidence->querySelector('template')->getAttribute('x-for'))->toEndWith('equipmentResult.hints.'.$key.'.evidence');
    }
});

it('binds scene attribution to the registered asset and hides rotation controls for fauna', function () {
    app(ImportPackage::class)->handle(kbPackage());
    shopSetting(SettingKey::CreatorStage3d, true);
    shopSetting(SettingKey::CreatorExtended, true);

    $html = $this->get(route('creator.show'))->assertOk()->getContent();

    expect($html)
        ->toContain('x-if="sceneAsset(object.catalogId)?.attributionRequired"')
        ->toContain('x-show="!sceneAsset(object.catalogId)"')
        ->toContain('href="https://creativecommons.org/licenses/by/4.0/"')
        ->toContain('x-ref="sceneListHeading"');
    expect(substr_count($html, 'x-show="selectedAnchor?.area !== \'fauna\'"'))->toBe(2);
});

it('renders all 6 steps, dialog, aria-live region, reduced-motion styles and honest wording without forbidden stems', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $html = $this->get(route('creator.show'))->assertOk()->getContent();
    $css = (string) file_get_contents(resource_path('css/creator.css'));

    expect($html)
        ->toContain('id="creator-step-1"')
        ->toContain('id="creator-step-2"')
        ->toContain('id="creator-step-3"')
        ->toContain('id="creator-step-4"')
        ->toContain('id="creator-step-5"')
        ->toContain('id="creator-step-6"')
        ->toContain('@click="continueToAuth(config.loginUrl)"')
        ->toContain('@click="continueToAuth(config.registerUrl)"')
        ->toContain('@click="continueToAuth(config.consentsUrl)"')
        ->toContain('<dialog')
        ->toContain('</dialog>')
        ->toContain('aria-live="polite"')
        ->toContain('Schemat wybranego zbiornika i stref')
        ->toContain('Relacja pary: brak danych')
        ->toContain('Pokarmy dla ślimaków: brak danych w bazie')
        ->toContain('Moc i przepływ: brak danych w bazie');

    expect($css)->toContain('prefers-reduced-motion');
    expect($html)->not->toMatch('/potrzebn|obowi[aą]zkow/iu');
});

it('shows simulation inputs by default and hides them when the simulation setting is disabled', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $this->get(route('creator.show'))->assertOk()
        ->assertSeeInOrder([
            '<option value="today">Dziś</option>',
            '<option value="threeMonths">Za 3 miesiące</option>',
            '<option value="year">Za rok</option>',
        ], false)
        ->assertSee('Stan początkowy i warunki')
        ->assertSee('Wyniki dla wybranego okresu')
        ->assertSee('role="status" aria-atomic="true" x-text="simulationStatus"', false)
        ->assertSee('Wysokość w kadrze')
        ->assertSee('Dolna granica')
        ->assertSee('Górna granica')
        ->assertSee('Dlaczego?')
        ->assertSee('Partia')
        ->assertSee('Warunki zastosowania')
        ->assertSee('x-ref="sceneList"', false);

    shopSetting(SettingKey::CreatorSimulation, false);
    $this->get(route('creator.show'))->assertOk()
        ->assertDontSee('Stan początkowy i warunki')
        ->assertDontSee('Warunki zastosowania')
        ->assertDontSee('Wysokość w kadrze');
});

it('renders compatibility fallback for failed module startup and static opening frame', function () {
    app(ImportPackage::class)->handle(kbPackage());

    $this->get(route('creator.show'))->assertOk()
        ->assertSee('id="creator-browser-support" hidden', false)
        ->assertSee('Ta przeglądarka nie obsługuje kreatora. Otwórz go w aktualnej przeglądarce.')
        ->assertSee('<template id="creator-scripts">', false)
        ->assertSee('__creatorModuleLoaded', false)
        ->assertSee('data-creator-started', false)
        ->assertSee('window.Livewire.start', false)
        ->assertSee('id="creator-opening"', false);
});
