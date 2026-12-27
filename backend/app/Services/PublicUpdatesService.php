<?php

namespace App\Services;

use App\Enums\OfficialResultCompetitionPart;
use App\Enums\PublicUpdateType;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\NewsArticle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Public updates are a projection of what is public right now (ADR-065): no
 * copies, rows per user or cache. Whatever is hidden, deleted or reopened is
 * missing from the next read.
 */
class PublicUpdatesService
{
    public const LIMIT = 20;

    /**
     * Each source returns its own newest LIMIT items, so the merged cut is exact.
     *
     * @return list<array{type: PublicUpdateType, occurred_at: CarbonImmutable, context: array<string, string>, target: array<string, int|string>}>
     */
    public function latest(): array
    {
        // One snapshot: an item and the names of its parents cannot diverge.
        return DB::transaction(fn (): array => collect()
            ->concat($this->news())
            ->concat($this->championships())
            ->concat($this->categories())
            ->concat($this->officialResults())
            // Stable sort: ties keep the source order and, inside it, the newest id.
            ->sortByDesc(fn (array $update): int => $update['occurred_at']->getTimestamp())
            ->take(self::LIMIT)->values()->all());
    }

    /** Whether anything public right now happened after $since, or anything at all without it. */
    public function existsAfter(?CarbonImmutable $since): bool
    {
        foreach ([
            [$this->publishedNews(), 'published_at'],
            [$this->publishedChampionships(), 'published_at'],
            [$this->publishedCategories(), 'published_at'],
            [$this->currentOfficialResults(), 'officialized_at'],
        ] as [$source, $date]) {
            if ($source->when($since, fn (Builder $query) => $query->where($date, '>', $since))->exists()) {
                return true;
            }
        }

        return false;
    }

    /** The four sources, shared by the listing and the indicator so that they cannot diverge. */
    private function publishedNews(): Builder
    {
        return NewsArticle::query()->effectivelyPublished();
    }

    private function publishedChampionships(): Builder
    {
        return Championship::query()->effectivelyPublic()->whereNotNull('published_at');
    }

    private function publishedCategories(): Builder
    {
        return Category::query()->effectivelyPublic()->whereNotNull('published_at');
    }

    private function currentOfficialResults(): Builder
    {
        return CategoryOfficialResult::query()->official()
            ->whereHas('category', fn ($query) => $query->effectivelyPublic());
    }

    private function news(): Collection
    {
        return $this->publishedNews()->newestFirst()->limit(self::LIMIT)
            ->get(['id', 'slug', 'title', 'published_at'])
            ->map(fn (NewsArticle $article): array => $this->update(
                PublicUpdateType::NEWS_PUBLISHED,
                $article->published_at,
                ['title' => $article->title],
                ['type' => 'news', 'slug' => $article->slug],
            ));
    }

    private function championships(): Collection
    {
        return $this->publishedChampionships()
            ->orderByDesc('published_at')->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'name', 'published_at'])
            ->map(fn (Championship $championship): array => $this->update(
                PublicUpdateType::CHAMPIONSHIP_PUBLISHED,
                $championship->published_at,
                ['championship_name' => $championship->name],
                ['type' => 'championship', 'id' => $championship->id],
            ));
    }

    private function categories(): Collection
    {
        return $this->publishedCategories()
            ->with('championship:id,name')
            ->orderByDesc('published_at')->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'championship_id', 'name', 'published_at'])
            ->map(fn (Category $category): array => $this->categoryUpdate(
                PublicUpdateType::CATEGORY_PUBLISHED, $category->published_at, $category,
            ));
    }

    /** Only the fact: no names, positions, scores, actors or reasons are read. */
    private function officialResults(): Collection
    {
        return $this->currentOfficialResults()
            ->with(['category:id,championship_id,name', 'category.championship:id,name'])
            ->orderByDesc('officialized_at')->orderByDesc('id')->limit(self::LIMIT)
            ->get(['id', 'category_id', 'competition_part', 'officialized_at'])
            ->map(fn (CategoryOfficialResult $result): array => $this->categoryUpdate(
                match ($result->competition_part) {
                    OfficialResultCompetitionPart::LEAGUE => PublicUpdateType::LEAGUE_RESULT_OFFICIALIZED,
                    OfficialResultCompetitionPart::CUP => PublicUpdateType::CUP_RESULT_OFFICIALIZED,
                },
                $result->officialized_at,
                $result->category,
            ));
    }

    private function categoryUpdate(PublicUpdateType $type, CarbonImmutable|string $occurredAt, Category $category): array
    {
        return $this->update(
            $type,
            $occurredAt,
            ['category_name' => $category->name, 'championship_name' => $category->championship->name],
            ['type' => 'category', 'id' => $category->id],
        );
    }

    /** Championship and Category do not cast published_at: their sources are fingerprinted by the schedule guards. */
    private function update(PublicUpdateType $type, CarbonImmutable|string $occurredAt, array $context, array $target): array
    {
        return [
            'type' => $type,
            'occurred_at' => CarbonImmutable::parse($occurredAt, 'UTC'),
            'context' => $context,
            'target' => $target,
        ];
    }
}
