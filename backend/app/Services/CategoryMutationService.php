<?php

namespace App\Services;

use App\Exceptions\CategoryArchivedException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\User;
use App\Services\LeagueCompetition\LeagueProvenance;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

class CategoryMutationService
{
    public function __construct(
        private readonly CompetitionImageService $covers,
        private readonly LeagueProvenance $provenance,
    ) {}

    public function create(Championship $championship, array $attributes, ?UploadedFile $image = null, ?User $actor = null): Category
    {
        return $this->persist(new Category(['championship_id' => $championship->id]), $attributes, $image, false, $actor);
    }

    public function update(Category $category, array $attributes, ?UploadedFile $image = null, bool $removeImage = false): Category
    {
        return $this->persist($category, $attributes, $image, $removeImage);
    }

    private function persist(Category $category, array $attributes, ?UploadedFile $image, bool $removeImage, ?User $actor = null): Category
    {
        $isPublic = (bool) $attributes['is_public'];
        $seasonId = $isPublic ? Championship::query()->whereKey($category->championship_id)->value('season_id') : null;

        return $this->covers->mutate($image, $removeImage, function (?string $newKey, callable $obsolete) use ($category, $attributes, $removeImage, $actor, $isPublic, $seasonId): Category {
            $publicBranch = $isPublic && CompetitionPublication::lockPublicBranch((int) $category->championship_id, $seasonId);
            $parent = $category->exists ? null : Championship::query()->lockForUpdate()->findOrFail($category->championship_id);
            $category = $category->exists
                ? Category::query()->lockForUpdate()->findOrFail($category->getKey())
                : clone $category;

            $category->fill([
                'name' => $attributes['name'],
                'slug' => Str::slug($attributes['name']),
                'description' => $attributes['description'] ?? null,
                'level' => $attributes['level'] ?? null,
                'gender' => $attributes['gender'],
                'age_group' => $attributes['age_group'],
                'status' => $attributes['status'],
            ]);
            if ($category->isDirty(['level', 'gender', 'age_group', 'status'])) {
                CategoryArchivedException::assertActive($category);
            }
            CompetitionPublication::declare($category, $isPublic, $publicBranch);
            $this->covers->saveWithImage($category, $newKey, $removeImage, $obsolete);

            if ($parent !== null) {
                $this->provenance->establish($category->id, $parent->id, $parent->type->value, 'empty_instrumented', $actor);
            }

            return $category->refresh();
        });
    }
}
