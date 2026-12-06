<?php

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
