<?php

namespace App\Domain\Advisor\Engine;

/** Wszystkie 5 obszarów bazy wiedzy (czysty PHP w silniku, bez zależności od modułu KnowledgeBase). */
enum CatalogArea: string
{
    case Fauna = 'fauna';
    case Flora = 'flora';
    case Equipment = 'equipment';
    case Care = 'care';
    case Decorations = 'decorations';

    public function label(): string
    {
        return match ($this) {
            self::Fauna => 'Fauna',
            self::Flora => 'Flora',
            self::Equipment => 'Sprzęt',
            self::Care => 'Pielęgnacja',
            self::Decorations => 'Dekoracje',
        };
    }
}
