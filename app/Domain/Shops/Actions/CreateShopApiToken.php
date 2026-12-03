<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Settings\SettingKey;
use App\Domain\Settings\Settings;
use App\Domain\Shops\Access;
use App\Domain\Shops\Data\CreatedShopApiToken;
use App\Domain\Shops\Models\Shop;
use App\Domain\Shops\Models\ShopApiAbility;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy nowy token Sanctum przypięty do encji `Shop` (wyłącznie właściciel sklepu).
 * Pełna wartość tokenu jest zwracana dokładnie raz w `CreatedShopApiToken::$plainTextToken`.
 */
class CreateShopApiToken
{
    public function __construct(
        private Access $access,
        private Settings $settings,
    ) {}

    /**
     * @param  list<string>  $abilities
     */
    public function handle(
        User $actor,
        Shop $shop,
        string $name,
        array $abilities,
        ?DateTimeInterface $expiresAt = null,
    ): CreatedShopApiToken {
        $this->access->authorizeOwner($actor, $shop->id);

        $trimmedName = trim($name);
        $normalizedAbilities = array_values(array_unique(array_map('strval', $abilities)));
        $expiresCarbon = $expiresAt !== null ? Carbon::instance($expiresAt)->utc() : null;

        Validator::make([
            'name' => $trimmedName,
            'abilities' => $normalizedAbilities,
            'expires_at' => $expiresCarbon,
        ], [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', Rule::in(ShopApiAbility::values())],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ], [], [
            'name' => 'nazwa tokenu',
            'abilities' => 'zakresy uprawnień',
            'expires_at' => 'data wygaśnięcia',
        ])->validate();

        /** @var array<string, mixed> $config */
        $config = $this->settings->get(SettingKey::ShopIntegrationApi);
        $maxTokens = max(1, (int) ($config['max_tokens_per_shop'] ?? 5));

        return DB::transaction(function () use ($actor, $shop, $trimmedName, $normalizedAbilities, $expiresCarbon, $maxTokens): CreatedShopApiToken {
            $lockedShop = Shop::lockForUpdate()->findOrFail($shop->id);
            $this->access->authorizeOwner($actor, $lockedShop->id);

            $activeCount = $lockedShop->tokens()
                ->where(static function ($q): void {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->count();

            if ($activeCount >= $maxTokens) {
                throw ValidationException::withMessages([
                    'token' => "Osiągnięto maksymalną liczbę aktywnych tokenów API dla sklepu ({$maxTokens}). Unieważnij nieużywany token, aby utworzyć nowy.",
                ]);
            }

            $created = $lockedShop->createToken($trimmedName, $normalizedAbilities, $expiresCarbon);

            activity()
                ->performedOn($lockedShop)
                ->causedBy($actor)
                ->withProperties([
                    'token_id' => $created->accessToken->getKey(),
                    'token_name' => $trimmedName,
                    'abilities' => $normalizedAbilities,
                    'expires_at' => $expiresCarbon?->toIso8601String(),
                ])
                ->log('Utworzono token API sklepu.');

            return new CreatedShopApiToken(
                token: $created->accessToken,
                plainTextToken: $created->plainTextToken,
            );
        });
    }
}
