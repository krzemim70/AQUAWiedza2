<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Models\ShopCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Usuwa kategorię sklepu (bez podkategorii) z kontrolą Policy i wpisem audytu. */
class DeleteShopCategory
{
    public function handle(User $actor, ShopCategory $category): void
    {
        Gate::forUser($actor)->authorize('delete', $category);

        DB::transaction(function () use ($actor, $category): void {
            $locked = ShopCategory::query()->lockForUpdate()->findOrFail($category->id);
            if ($locked->children()->exists()) {
                throw ValidationException::withMessages([
                    'category' => 'Nie można usunąć działu, który ma podkategorie.',
                ]);
            }

            $snapshot = [
                'id' => $locked->id,
                'parent_id' => $locked->parent_id,
                'slug' => $locked->slug,
                'name' => $locked->name,
                'area' => $locked->area->value,
            ];

            $locked->delete();

            activity('shop_categories')
                ->performedOn($locked)
                ->causedBy($actor)
                ->event('deleted')
                ->withProperties(['old' => $snapshot])
                ->log('Usunięto kategorię sklepu.');
        });
    }
}
