<?php

namespace App\Domain\Campaigns\Models;

enum AdSlotMode: string
{
    case OwnOnly = 'own_only';
    case ExternalOnly = 'external_only';
    case OwnThenExternal = 'own_then_external';

    public function label(): string
    {
        return match ($this) {
            self::OwnOnly => 'Tylko banery własne',
            self::ExternalOnly => 'Tylko kod zewnętrzny',
            self::OwnThenExternal => 'Własne, potem kod zewnętrzny',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $mode) {
            $options[$mode->value] = $mode->label();
        }

        return $options;
    }
}
