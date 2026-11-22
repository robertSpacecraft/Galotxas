<?php

namespace App\Services;

use App\Enums\OfficialResultMutationImpact;
use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\Season;
use App\Services\CompetitionHistory\CategoryDeletionPrerequisites;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Throwable;

class OfficialResultProtectedDeletionService
{
    public function __construct(
        private readonly CompetitionImageService $covers,
        private readonly OfficialResultMutationGuard $guard,
        private readonly OfficialResultLockService $locks,
        private readonly CompetitionDestructiveTransaction $categoryTransaction,
        private readonly CompetitiveHistoryEvidenceReader $history,
        private readonly CompetitiveHistoryProtection $protection,
        private readonly CategoryDeletionPrerequisites $categoryPrerequisites,
    ) {}

    public function deleteCategory(Category $category): void
    {
        $entered = false;
        $rootInvoked = false;
        try {
            $this->categoryPrerequisites->assertSupported();
            $scope = CompetitionDestructionScope::category((int) $category->id);
            $rootInvoked = true;
            $this->categoryTransaction->run(function (CompetitionTransactionContext $tx) use ($scope, &$entered): void {
                $entered = true;
                $locked = Category::query()->lockForUpdate()->findOrFail($scope->id);
                $this->guardOfficialHistoryForDeletion([(int) $locked->id]);
                $evidence = $this->history->read($tx, $scope);
                $evaluation = $this->protection->evaluate($tx, $evidence, $scope);
                if ($evaluation->outcome !== CompetitiveHistoryOutcome::ALLOW_CORE) {
                    throw new CategoryDeletionConflictException($evaluation->outcome);
                }
                $tx->assertEvidence($evidence, $scope);
                $this->deleteAndCleanup($locked, [$locked->image_path]);
            }, reportPreflightFailure: true);
        } catch (CategoryDeletionConflictException|OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException|ModelNotFoundException|CompetitionTransactionFailureException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if (! $rootInvoked) {
                throw CompetitionTransactionFailureException::beforeStart($exception);
            }
            // E6 propagates ordinary application errors only after an ACKed
            // rollback. Errors before entering its callback establish no ACK.
            $code = null;
            for ($cause = $exception; $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException && isset($cause->errorInfo[1])) {
                    $code = (int) $cause->errorInfo[1];
                    break;
                }
            }
            throw new CompetitionTransactionFailureException(
                $entered ? 'rolled_back' : 'rollback_unconfirmed', $code, $exception,
                databaseErrorSource: $code === null ? null : 'unattributed', operationFailures: [$exception],
            );
        }
    }

    public function deleteChampionship(Championship $championship): void
    {
        DB::transaction(function () use ($championship): void {
            $championship = Championship::query()->lockForUpdate()->findOrFail($championship->id);
            $categoryIds = Category::query()
                ->where('championship_id', $championship->id)
                ->orderBy('id')
                ->pluck('id');

            $this->guardAndLockForDeletion($categoryIds);
            $keys = Category::query()->whereKey($categoryIds)->lockForUpdate()->pluck('image_path');
            $keys->push($championship->image_path);
            $this->deleteAndCleanup($championship, $keys);
        });
    }

    public function deleteSeason(Season $season): void
    {
        DB::transaction(function () use ($season): void {
            $season = Season::query()->lockForUpdate()->findOrFail($season->id);
            $championships = $season->championships()->orderBy('id')->lockForUpdate()->get();
            $categoryIds = Category::query()
                ->whereHas('championship', fn ($query) => $query->where('season_id', $season->id))
                ->orderBy('id')
                ->pluck('id');

            $this->guardAndLockForDeletion($categoryIds);
            $keys = Category::query()->whereKey($categoryIds)->lockForUpdate()->pluck('image_path');
            $keys = $keys->concat($championships->pluck('image_path'))->push($season->image_path);
            $this->deleteAndCleanup($season, $keys);
        });
    }

    private function deleteAndCleanup(Season|Championship|Category $entity, iterable $keys): void
    {
        if (! $entity->delete()) {
            throw new RuntimeException('No se pudo eliminar la entidad de competición.');
        }

        foreach (collect($keys)->filter(fn ($key) => $this->covers->isManaged($key))->uniqueStrict() as $key) {
            $this->covers->cleanupAfterCommit($key);
        }
    }

    private function guardAndLockForDeletion(iterable $categoryIds): void
    {
        $ids = collect($categoryIds)->map(static fn ($id): int => (int) $id)->all();

        $this->guardOfficialHistoryForDeletion($ids);
        $this->locks->lockRoundsAndMatches($ids);
        $this->locks->lockEntriesAndTeams($ids);
    }

    private function guardOfficialHistoryForDeletion(array $ids): void
    {
        $this->guard->lockAndGuardCategories(
            $ids,
            OfficialResultMutationImpact::CATEGORY_DELETE
        );

        if (CategoryOfficialResult::query()->whereIn('category_id', $ids)->exists()) {
            throw new OfficialResultHistoryDeletionBlockedException;
        }

    }
}
