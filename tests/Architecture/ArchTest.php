<?php

use Pest\Arch\Repositories\ObjectsRepository;
use PHPUnit\Architecture\Elements\ObjectDescription;

arch()->preset()->php();
arch()->preset()->security();

arch('domain stays UI-agnostic')
    ->expect('App\Domain')
    ->not->toUse(['Filament', 'Livewire', 'App\Http']);

arch('advisor engine is pure PHP')
    ->expect('App\Domain\Advisor\Engine')
    ->not->toUse('Illuminate');

arch('aquarium calculators stay pure PHP')
    ->expect('App\Domain\Aquarium\Calculators')
    ->not->toUse(['Illuminate', 'Filament', 'Livewire', 'App\Http']);

test('campaigns module stays within its domain boundaries', function (): void {
    $objects = ObjectsRepository::getInstance()->allByNamespace('App\Domain', false);
    $campaignObjects = array_values(array_filter(
        $objects,
        static fn (object $object): bool => $object instanceof ObjectDescription
            && str_starts_with($object->name, 'App\\Domain\\Campaigns\\'),
    ));

    expect($campaignObjects)->not->toBeEmpty();

    $violations = [];
    foreach ($campaignObjects as $object) {
        foreach ($object->uses as $use) {
            $isForeignDomain = str_starts_with($use, 'App\\Domain\\')
                && ! str_starts_with($use, 'App\\Domain\\Campaigns\\')
                && ! str_starts_with($use, 'App\\Domain\\Settings\\');

            $isUiLayer = str_starts_with($use, 'Filament\\')
                || str_starts_with($use, 'Livewire\\')
                || str_starts_with($use, 'App\\Http\\');

            if ($isForeignDomain || $isUiLayer) {
                $violations[] = "{$object->name} -> {$use}";
            }
        }
    }

    expect($violations)->toBe([]);
});

test('shops services subnamespace stays within Shops and Settings boundaries', function (): void {
    $objects = ObjectsRepository::getInstance()->allByNamespace('App\Domain', false);
    $serviceObjects = array_values(array_filter(
        $objects,
        static fn (object $object): bool => $object instanceof ObjectDescription
            && str_starts_with($object->name, 'App\\Domain\\Shops\\Services\\'),
    ));

    expect($serviceObjects)->not->toBeEmpty();

    $violations = [];
    foreach ($serviceObjects as $object) {
        foreach ($object->uses as $use) {
            $isForeignDomain = str_starts_with($use, 'App\\Domain\\')
                && ! str_starts_with($use, 'App\\Domain\\Shops\\')
                && ! str_starts_with($use, 'App\\Domain\\Settings\\');

            $isUiLayer = str_starts_with($use, 'Filament\\')
                || str_starts_with($use, 'Livewire\\')
                || str_starts_with($use, 'App\\Http\\');

            if ($isForeignDomain || $isUiLayer) {
                $violations[] = "{$object->name} -> {$use}";
            }
        }
    }

    expect($violations)->toBe([]);
});

arch('no debug calls')->expect(['dd', 'dump', 'ray'])->not->toBeUsed();

arch('env() only in config')->expect('env')->not->toBeUsed()->ignoring('config');

arch('shops domain does not query knowledge base models directly')
    ->expect('App\Domain\Shops')
    ->not->toUse([
        'App\Domain\KnowledgeBase\Models\Batch',
        'App\Domain\KnowledgeBase\Models\Description',
        'App\Domain\KnowledgeBase\Models\Entry',
        'App\Domain\KnowledgeBase\Models\Photo',
        'App\Domain\KnowledgeBase\Models\Record',
        'App\Domain\KnowledgeBase\Models\RecordSpec',
        'App\Domain\KnowledgeBase\Models\RegistryEntry',
        'App\Domain\KnowledgeBase\Models\SimulationFact',
    ]);
