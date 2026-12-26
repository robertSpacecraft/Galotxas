<?php

namespace App\Services;

use App\Enums\OfficialResultCompetitionPart;
use App\Enums\OfficialResultMutationImpact;
use App\Enums\OfficialResultStatus;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\CupCompetition\CupOfficialSchemaResolver;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OfficialResultMutationGuard
{
    public function __construct(
        private readonly OfficialResultLockService $locks,
        private readonly CupOfficialSchemaResolver $cupSchemas,
    ) {}

    public function lockAndGuard(
        Category|int $category,
        OfficialResultMutationImpact $impact,
    ): OfficialResultLock {
        $lock = $this->locks->lockCategoryAndCurrentOfficialResults($category);
        $this->assertAllowed($lock, $impact);

        return $lock;
    }

    /**
     * @return Collection<int, OfficialResultLock>
     */
    public function lockAndGuardCategories(
        iterable $categoryIds,
        OfficialResultMutationImpact $impact,
    ): Collection {
        $locks = $this->locks->lockCategoriesAndCurrentOfficialResults($categoryIds);

        $locks->each(fn (OfficialResultLock $lock) => $this->assertAllowed($lock, $impact));

        return $locks;
    }

    public function lockAndGuardMatch(GameMatch|int $match, bool $guardOfficialResults = true): GameMatch
    {
        $this->locks->assertInsideTransaction();

        $matchId = $match instanceof GameMatch ? $match->getKey() : $match;
        $coordinates = DB::table('game_matches')
            ->join('rounds', 'rounds.id', '=', 'game_matches.round_id')
            ->where('game_matches.id', $matchId)
            ->select('game_matches.round_id', 'rounds.category_id')
            ->first();

        if ($coordinates === null) {
            throw (new ModelNotFoundException)->setModel(GameMatch::class, [$matchId]);
        }

        $categoryLock = $this->locks->lockCategoryAndCurrentOfficialResults(
            (int) $coordinates->category_id
        );

        CategoryArchivedException::assertActive($categoryLock->category);

        /** @var Round $lockedRound */
        $lockedRound = Round::query()
            ->whereKey((int) $coordinates->round_id)
            ->where('category_id', $categoryLock->category->id)
            ->lockForUpdate()
            ->firstOrFail();

        /** @var GameMatch $lockedMatch */
        $lockedMatch = GameMatch::query()
            ->whereKey($matchId)
            ->where('round_id', $lockedRound->id)
            ->lockForUpdate()
            ->firstOrFail();

        $impact = $this->classifyMatchImpact($lockedRound, $categoryLock);

        // Preliminary reschedule proposals historically do not mutate official
        // results. They still need the same category-first serialization.
        if ($guardOfficialResults && $impact !== null) {
            $this->assertAllowed($categoryLock, $impact);
        }

        $lockedRound->setRelation('category', $categoryLock->category);
        $lockedMatch->setRelation('round', $lockedRound);

        return $lockedMatch;
    }

    /** Same rule as lockAndGuardMatch() for a consistent read; it never authorizes a write. */
    public function assertMatchAllowedForRead(GameMatch $match): void
    {
        $category = Category::query()->findOrFail($match->round->category_id);
        CategoryArchivedException::assertActive($category);
        $current = new OfficialResultLock($category, CategoryOfficialResult::query()
            ->where('category_id', $category->id)->where('status', OfficialResultStatus::OFFICIAL->value)->get());
        $impact = $this->classifyMatchImpact($match->round, $current);
        if ($impact !== null) {
            $this->assertAllowed($current, $impact);
        }
    }

    public function assertAllowed(
        OfficialResultLock $lock,
        OfficialResultMutationImpact $impact,
    ): void {
        if ($impact !== OfficialResultMutationImpact::CATEGORY_DELETE) {
            CategoryArchivedException::assertActive($lock->category);
        }

        $this->assertOfficialAllows($lock, $impact);
    }

    public function assertOfficialAllows(OfficialResultLock $lock, OfficialResultMutationImpact $impact): void
    {
        $blockingParts = $impact->blockingParts();

        $blocked = $lock->currentOfficialResults->contains(
            static fn ($result): bool => in_array($result->competition_part, $blockingParts, true)
        );

        if ($blocked) {
            throw new OfficialResultMutationBlockedException;
        }
    }

    /**
     * Cup v1 never protected the third-place match as official evidence. A current
     * Cup v2 version freezes all four positions, so its third place is decisive.
     */
    public function classifyMatchImpact(Round $round, ?OfficialResultLock $lock = null): ?OfficialResultMutationImpact
    {
        if ($round->type === 'league') {
            return OfficialResultMutationImpact::LEAGUE_RESULT;
        }

        if ($round->type === 'cup' && $round->phase === 'cup') {
            if (in_array($round->stage, ['semifinal', 'final'], true)) {
                return OfficialResultMutationImpact::CUP_DECISIVE;
            }

            if ($round->stage === 'third_place') {
                return $lock !== null && $this->currentCupIsV2($lock) ? OfficialResultMutationImpact::CUP_DECISIVE : null;
            }
        }

        return OfficialResultMutationImpact::AMBIGUOUS_MATCH;
    }

    private function currentCupIsV2(OfficialResultLock $lock): bool
    {
        $cup = $lock->currentOfficialResults->first(fn ($result): bool => $result->competition_part === OfficialResultCompetitionPart::CUP);

        // An ambiguous root fails closed inside the resolver.
        return $cup !== null && $this->cupSchemas->resolve((int) $cup->id) === CupOfficialSchemaResolver::V2;
    }
}
