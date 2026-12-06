<?php

namespace App\Domain\Shops\Actions;

use App\Domain\Shops\Data\SaveShopCategoryData;
use App\Domain\Shops\Models\ShopCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Tworzy lub aktualizuje kategorię sklepu wraz z walidacją hierarchii (maks. 2 poziomy),
 * mapowania kolumny katalogu, limitu tytułu SEO (65 znaków) i wpisem audytu.
 */
class SaveShopCategory
{
    public function handle(User $actor, SaveShopCategoryData $data, ?ShopCategory $category = null): ShopCategory
    {
        if ($category === null) {
            Gate::forUser($actor)->authorize('create', ShopCategory::class);
        } else {
            Gate::forUser($actor)->authorize('update', $category);
        }

        $slug = Str::lower(trim($data->slug));
        $name = Str::squish($data->name);
        $filterColumn = self::nullableTrim($data->filterColumn);
        $filterValue = self::nullableTrim($data->filterValue);
        $intro = self::nullableTrim($data->intro);
        $description = self::nullableTrim($data->description);
        $seoTitle = self::nullableTrim($data->seoTitle);
        $seoDescription = self::nullableTrim($data->seoDescription);

        Validator::make(
            [
                'parent_id' => $data->parentId,
                'slug' => $slug,
                'name' => $name,
                'filter_column' => $filterColumn,
                'filter_value' => $filterValue,
                'intro' => $intro,
                'description' => $description,
                'seo_title' => $seoTitle,
                'seo_description' => $seoDescription,
                'sort_order' => $data->sortOrder,
                'active' => $data->active,
            ],
            [
                'parent_id' => ['nullable', 'integer', 'exists:shop_categories,id'],
                'slug' => [
                    'required',
                    'string',
                    'max:120',
                    'regex:/^[a-z0-9-]+$/',
                    Rule::unique('shop_categories', 'slug')->ignore($category?->id),
                ],
                'name' => ['required', 'string', 'max:120'],
                'filter_column' => ['nullable', 'string', 'max:64'],
                'filter_value' => ['nullable', 'string', 'max:255'],
                'intro' => ['nullable', 'string', 'max:2000'],
                'description' => ['nullable', 'string', 'max:10000'],
                'seo_title' => ['nullable', 'string', 'max:65'],
                'seo_description' => ['nullable', 'string', 'max:320'],
                'sort_order' => ['required', 'integer', 'min:0', 'max:100000'],
                'active' => ['required', 'boolean'],
            ],
            [
                'slug.regex' => 'Adres (slug) może zawierać wyłącznie małe litery a-z, cyfry i myślniki.',
                'seo_title.max' => 'Tytuł SEO może mieć maksymalnie 65 znaków.',
            ],
            [
                'parent_id' => 'dział nadrzędny',
                'slug' => 'adres (slug)',
                'name' => 'nazwa kategorii',
                'filter_column' => 'kolumna filtra',
                'filter_value' => 'wartość filtra',
                'intro' => 'wstęp',
                'description' => 'opis',
                'seo_title' => 'tytuł SEO',
                'seo_description' => 'opis SEO',
                'sort_order' => 'kolejność',
                'active' => 'aktywność',
            ],
        )->validate();

        $allowedColumns = ShopCategory::allowedFilterColumns($data->area);
        if ($filterColumn !== null && ! in_array($filterColumn, $allowedColumns, true)) {
            throw ValidationException::withMessages([
                'filter_column' => 'Wybrana kolumna filtra nie należy do obszaru '.$data->area->label().'.',
            ]);
        }

        if ($filterColumn !== null && $filterValue === null) {
            throw ValidationException::withMessages([
                'filter_value' => 'Podaj wartość filtra dla wybranej kolumny.',
            ]);
        }

        if ($filterColumn === null && $filterValue !== null) {
            throw ValidationException::withMessages([
                'filter_column' => 'Wybierz kolumnę filtra dla podanej wartości.',
            ]);
        }

        if ($data->parentId !== null && $filterColumn === null) {
            throw ValidationException::withMessages([
                'filter_column' => 'Podkategoria musi wskazywać kolumnę i wartość filtra z bazy wiedzy.',
            ]);
        }

        return DB::transaction(function () use (
            $actor,
            $data,
            $category,
            $slug,
            $name,
            $filterColumn,
            $filterValue,
            $intro,
            $description,
            $seoTitle,
            $seoDescription,
        ): ShopCategory {
            $isNew = $category === null;
            $old = null;

            if ($category !== null) {
                $category = ShopCategory::query()->lockForUpdate()->findOrFail($category->id);
                $old = self::auditSnapshot($category);
            } else {
                $category = new ShopCategory;
            }

            if ($data->parentId !== null) {
                if (! $isNew && $data->parentId === $category->id) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Kategoria nie może być własnym działem nadrzędnym.',
                    ]);
                }

                $parent = ShopCategory::query()->lockForUpdate()->findOrFail($data->parentId);
                if ($parent->parent_id !== null) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Kategorie sklepu mają maksymalnie dwa poziomy (dział i podkategoria).',
                    ]);
                }

                if ($parent->area !== $data->area) {
                    throw ValidationException::withMessages([
                        'area' => 'Podkategoria musi mieć ten sam obszar bazy wiedzy co dział nadrzędny.',
                    ]);
                }

                if (! $isNew && $category->children()->exists()) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Dział posiadający podkategorie nie może zostać podkategorią.',
                    ]);
                }
            } elseif (! $isNew && $category->area !== $data->area && $category->children()->exists()) {
                throw ValidationException::withMessages([
                    'area' => 'Nie można zmienić obszaru działu, który posiada podkategorie.',
                ]);
            }

            $category->fill([
                'parent_id' => $data->parentId,
                'slug' => $slug,
                'name' => $name,
                'area' => $data->area,
                'filter_column' => $filterColumn,
                'filter_value' => $filterValue,
                'intro' => $intro,
                'description' => $description,
                'seo_title' => $seoTitle,
                'seo_description' => $seoDescription,
                'sort_order' => $data->sortOrder,
                'active' => $data->active,
                'updated_by' => $actor->id,
            ]);
            $category->save();

            activity('shop_categories')
                ->performedOn($category)
                ->causedBy($actor)
                ->event($isNew ? 'created' : 'updated')
                ->withProperties([
                    'old' => $old,
                    'new' => self::auditSnapshot($category),
                ])
                ->log($isNew ? 'Utworzono kategorię sklepu.' : 'Zaktualizowano kategorię sklepu.');

            return $category->refresh();
        });
    }

    private static function nullableTrim(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /** @return array<string, mixed> */
    private static function auditSnapshot(ShopCategory $category): array
    {
        return [
            'parent_id' => $category->parent_id,
            'slug' => $category->slug,
            'name' => $category->name,
            'area' => $category->area->value,
            'filter_column' => $category->filter_column,
            'filter_value' => $category->filter_value,
            'seo_title' => $category->seo_title,
            'seo_description' => $category->seo_description,
            'sort_order' => $category->sort_order,
            'active' => $category->active,
        ];
    }
}
