<?php

namespace App\Services;

use App\Enums\OfficialResultMutationImpact;
use App\Exceptions\AncestorDeletionConflictException;
use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\Season;
use App\Services\CompetitionHistory\AncestorDeletionPrerequisites;
use App\Services\CompetitionHistory\AncestorMediaCleanup;
use App\Services\CompetitionHistory\CategoryDeletionPrerequisites;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use App\Services\CompetitionHistory\LockedAncestorDeletionScope;
use App\Services\Media\ManagedMediaOwners;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;
use Throwable;

class OfficialResultProtectedDeletionService
{
    public function __construct(
        private readonly CompetitionImageService $covers,
        private readonly OfficialResultMutationGuard $guard,
        private readonly CompetitionDestructiveTransaction $categoryTransaction,
        private readonly CompetitiveHistoryEvidenceReader $history,
        private readonly CompetitiveHistoryProtection $protection,
        private readonly CategoryDeletionPrerequisites $categoryPrerequisites,
        private readonly AncestorDeletionPrerequisites $ancestorPrerequisites,
        private readonly AncestorMediaCleanup $ancestorMedia,
        private readonly ManagedMediaOwners $mediaOwners,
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
                $keys = [$locked->image_path];
                if ($this->covers->isManaged($locked->image_path)) {
                    $owner = $this->mediaOwners->firstSurvivingOwner(
                        $tx->connection, $locked->image_path, ['categories' => [(int) $locked->id]], $tx->assertActive(...),
                    );
                    if ($owner !== null) {
                        $keys = [];
                        $context = ['root_type' => 'categories', 'root_id' => $locked->id,
                            'key_sha256' => hash('sha256', $locked->image_path), 'surviving_domain' => $owner['domain'], 'surviving_id' => $owner['id']];
                        try {
                            Log::warning('E6 category deletion retained shared media.', $context);
                        } catch (Throwable) {
                            error_log('E6 category deletion retained shared media: '.json_encode($context));
                        }
                    }
                }
                $this->deleteAndCleanup($locked, $keys);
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
        $this->deleteAncestor(CompetitionDestructionScope::championship((int) $championship->id));
    }

    public function deleteSeason(Season $season): void
    {
        $this->deleteAncestor(CompetitionDestructionScope::season((int) $season->id));
    }

    private function deleteAncestor(CompetitionDestructionScope $scope): void
    {
        $entered = $rootInvoked = false;
        try {
            $this->ancestorPrerequisites->assertSupported();
            $rootInvoked = true;
            $this->categoryTransaction->run(function (CompetitionTransactionContext $tx) use ($scope, &$entered): void {
                $entered = true;
                $locked = LockedAncestorDeletionScope::acquire($tx, $scope);
                $this->guardOfficialHistoryForDeletion($locked->categoryIds());
                $evidence = $this->history->read($tx, $scope);
                $locked->assertEvidence($evidence);
                $evaluation = $this->protection->evaluate($tx, $evidence, $scope);
                if ($evaluation->outcome !== CompetitiveHistoryOutcome::ALLOW_CORE) {
                    throw new AncestorDeletionConflictException($evaluation->outcome, $scope->kind);
                }
                $keys = $this->ancestorMedia->eligibleKeys($tx, $locked);
                $tx->assertEvidence($evidence, $scope);
                $this->deleteAndCleanup($locked->root, $keys);
            }, reportPreflightFailure: true);
        } catch (AncestorDeletionConflictException|OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException|ModelNotFoundException|CompetitionTransactionFailureException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            if (! $rootInvoked) {
                throw CompetitionTransactionFailureException::beforeStart($exception);
            }
            // An ordinary callback error escapes E6 only after confirmed rollback.
            throw new CompetitionTransactionFailureException(
                $entered ? 'rolled_back' : 'rollback_unconfirmed', null, $exception,
                operationFailures: [$exception],
            );
        }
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
