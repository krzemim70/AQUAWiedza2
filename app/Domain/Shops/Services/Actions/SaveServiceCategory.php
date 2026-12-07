<?php

namespace App\Domain\Shops\Services\Actions;

use App\Domain\Shops\Services\Data\ServiceCategoryData;
use App\Domain\Shops\Services\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Tworzy lub aktualizuje kategorię usług (maksymalnie dwa poziomy drzewa) wraz z polami SEO i audytem. */
class SaveServiceCategory
{
    public function handle(User $actor, ServiceCategoryData $data, ?ServiceCategory $category = null): ServiceCategory
    {
        if ($category !== null) {
            Gate::forUser($actor)->authorize('update', $category);
        } else {
            Gate::forUser($actor)->authorize('create', ServiceCategory::class);
        }

        $name = trim($data->name);
        $rawSlug = trim($data->slug);
        $slug = Str::slug($rawSlug !== '' ? $rawSlug : $name);
        $intro = self::trimmedOrNull($data->intro);
        $description = self::trimmedOrNull($data->description);
        $seoTitle = self::trimmedOrNull($data->seoTitle);
        $seoDescription = self::trimmedOrNull($data->seoDescription);

        Validator::make(
            [
                'name' => $name,
                'slug' => $slug,
                'parent_id' => $data->parentId,
                'intro' => $intro,
                'description' => $description,
                'seo_title' => $seoTitle,
                'seo_description' => $seoDescription,
                'sort_order' => $data->sortOrder,
                'active' => $data->active,
            ],
            [
                'name' => ['required', 'string', 'max:120'],
                'slug' => [
                    'required',
                    'string',
                    'max:120',
                    'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                    Rule::unique('service_categories', 'slug')->ignore($category?->id),
                ],
                'parent_id' => ['nullable', 'integer', 'exists:service_categories,id'],
                'intro' => ['nullable', 'string', 'max:1000'],
                'description' => ['nullable', 'string', 'max:20000'],
                'seo_title' => ['nullable', 'string', 'max:160'],
                'seo_description' => ['nullable', 'string', 'max:320'],
                'sort_order' => ['required', 'integer', 'min:0', 'max:100000'],
                'active' => ['boolean'],
            ],
            [
                'slug.regex' => 'Slug może zawierać wyłącznie małe litery ASCII, cyfry i myślniki.',
                'slug.unique' => 'Kategoria usług o takim slugu już istnieje.',
            ],
            [
                'name' => 'nazwa kategorii',
                'slug' => 'slug',
                'parent_id' => 'kategoria nadrzędna',
                'intro' => 'wstęp',
                'description' => 'opis',
                'seo_title' => 'tytuł SEO',
                'seo_description' => 'opis SEO',
                'sort_order' => 'kolejność',
            ],
        )->validate();

        return DB::transaction(function () use (
            $actor,
            $category,
            $data,
            $name,
            $slug,
            $intro,
            $description,
            $seoTitle,
            $seoDescription,
        ): ServiceCategory {
            $isNew = $category === null;

            if ($category !== null) {
                $category = ServiceCategory::query()->lockForUpdate()->findOrFail($category->id);
            } else {
                $category = new ServiceCategory;
            }

            if ($data->parentId !== null) {
                if (! $isNew && $data->parentId === $category->id) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Kategoria nie może być własną kategorią nadrzędną.',
                    ]);
                }

                $parent = ServiceCategory::query()->lockForUpdate()->findOrFail($data->parentId);
                if ($parent->parent_id !== null) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Dozwolone są maksymalnie dwa poziomy kategorii usług.',
                    ]);
                }

                if (! $isNew && $category->children()->exists()) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Kategoria posiadająca podkategorie nie może zostać przeniesiona jako podkategoria.',
                    ]);
                }
            }

            $category->forceFill([
                'parent_id' => $data->parentId,
                'slug' => $slug,
                'name' => $name,
                'intro' => $intro,
                'description' => $description,
                'seo_title' => $seoTitle,
                'seo_description' => $seoDescription,
                'sort_order' => $data->sortOrder,
                'active' => $data->active,
                'updated_by' => $actor->id,
            ])->save();

            activity('service_categories')
                ->performedOn($category)
                ->causedBy($actor)
                ->event($isNew ? 'service_category_created' : 'service_category_updated')
                ->withProperties([
                    'parent_id' => $category->parent_id,
                    'slug' => $category->slug,
                    'name' => $category->name,
                    'seo_title' => $category->seo_title,
                    'seo_description' => $category->seo_description,
                    'sort_order' => $category->sort_order,
                    'active' => $category->active,
                ])
                ->log($isNew ? 'Utworzono kategorię usług.' : 'Zaktualizowano kategorię usług.');

            return $category->refresh();
        });
    }

    private static function trimmedOrNull(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
