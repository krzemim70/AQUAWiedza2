<?php

namespace App\Domain\Shops\Models;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Rzutowanie migawki sprzedawcy z zachowaniem stałej kolejności kluczy niezależnie od sortowania kolumny JSON w bazie.
 *
 * @implements CastsAttributes<array{name: string, nip: string, address: string|null, email: string|null, phone: string|null}|null, array{name: string, nip: string, address: string|null, email: string|null, phone: string|null}|null>
 */
class SellerSnapshotCast implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array{name: string, nip: string, address: string|null, email: string|null, phone: string|null}|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = match (true) {
            is_array($value) => $value,
            is_string($value) => json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            default => null,
        };
        if (! is_array($decoded)) {
            return null;
        }

        return [
            'name' => is_string($decoded['name'] ?? null) ? $decoded['name'] : '',
            'nip' => is_string($decoded['nip'] ?? null) ? $decoded['nip'] : '',
            'address' => is_string($decoded['address'] ?? null) ? $decoded['address'] : null,
            'email' => is_string($decoded['email'] ?? null) ? $decoded['email'] : null,
            'phone' => is_string($decoded['phone'] ?? null) ? $decoded['phone'] : null,
        ];
    }

    /**
     * @param  array{name: string, nip: string, address: string|null, email: string|null, phone: string|null}|null  $value
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode([
            'name' => $value['name'],
            'nip' => $value['nip'],
            'address' => $value['address'],
            'email' => $value['email'],
            'phone' => $value['phone'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
