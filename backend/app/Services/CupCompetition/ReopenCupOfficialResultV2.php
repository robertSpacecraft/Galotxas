<?php

namespace App\Services\CupCompetition;

use App\Enums\OfficialResultCompetitionPart;
use App\Enums\OfficialResultStatus;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\NoCurrentCupOfficialResultException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\OfficialResultConflict;
use App\Services\OfficialResultLockService;
use App\Services\OfficialResultReopenReasonService;
use Carbon\CarbonImmutable;

/**
 * B4.3b administrative reopening of an official Cup v2 version. It changes only
 * the permitted lifecycle columns of the root and verifies the whole aggregate
 * before and after. Sporting frontiers (validated results, generated phases and
 * withdrawal resolutions) are immutable facts and are not undone here.
 */
final class ReopenCupOfficialResultV2
{
    private const LIFECYCLE = ['status', 'current_slot', 'reopened_at', 'reopened_by_user_id', 'reopened_by_name_snapshot', 'reopen_reason'];

    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly OfficialResultLockService $locks,
        private readonly OfficialResultActorSnapshotService $actors,
        private readonly OfficialResultReopenReasonService $reasons,
        private readonly CupOfficialSchemaResolver $schemas,
        private readonly VerifyCupOfficialResult $verifier,
    ) {}

    public function reopen(Category|int $category, User $actor, string $reason, CategoryOfficialResult|int|null $expected = null): CategoryOfficialResult
    {
        $expectedId = $expected instanceof CategoryOfficialResult ? (int) $expected->id : $expected;
        try {
            return $this->transaction->run(fn (CompetitionTransactionContext $tx): CategoryOfficialResult => $this->apply($tx, $category, $actor, $reason, $expectedId));
        } catch (CompetitionTransactionFailureException $error) {
            if (OfficialResultConflict::recoverable($error)) {
                throw new OfficialResultConcurrencyConflictException($error);
            }

            throw $error;
        }
    }

    private function apply(CompetitionTransactionContext $tx, Category|int $category, User $actor, string $reason, ?int $expectedId): CategoryOfficialResult
    {
        $lock = $this->locks->lockCategoryAndCurrentOfficialResults($category);
        CategoryArchivedException::assertActive($lock->category);
        $current = $lock->currentOfficialResults
            ->filter(fn (CategoryOfficialResult $result): bool => $result->competition_part === OfficialResultCompetitionPart::CUP)->values();
        if ($current->isEmpty()) {
            throw new NoCurrentCupOfficialResultException;
        }
        Source::assert($current->count() === 1, 'una única Copa vigente');
        /** @var CategoryOfficialResult $result */
        $result = $current->first();
        if ($expectedId !== null && (int) $result->id !== $expectedId) {
            throw new OfficialResultConcurrencyConflictException;
        }
        Source::assert($this->schemas->resolve((int) $result->id, $tx->connection) === CupOfficialSchemaResolver::V2, 'esquema v2 esperado');
        $before = $this->verifier->verify((int) $result->id, $tx->connection);

        $identity = $this->locks->lockIdentitySources([], $actor, $tx);
        $actorName = $this->actors->snapshot($identity->actor);
        $normalized = $this->reasons->normalize($reason);
        $now = CarbonImmutable::now();
        // updated_at is not evidence, but v2 compares the root by value: keep it untouched.
        $result->timestamps = false;
        $result->forceFill([
            'status' => OfficialResultStatus::REOPENED, 'reopened_at' => $now, 'reopened_by_user_id' => $identity->actor->id,
            'reopened_by_name_snapshot' => $actorName, 'reopen_reason' => $normalized,
        ])->save();
        $result->timestamps = true;
        $result->refresh();
        Source::assert($result->status === OfficialResultStatus::REOPENED && $result->getAttribute('current_slot') === null
            && $result->reopened_at?->format('Y-m-d H:i:s') === $now->format('Y-m-d H:i:s')
            && $result->reopened_by_user_id === $identity->actor->id && $result->reopened_by_name_snapshot === $actorName
            && $result->reopen_reason === $normalized, 'lifecycle de reapertura');

        $after = $this->verifier->verify((int) $result->id, $tx->connection);
        $lifecycle = array_flip(self::LIFECYCLE);
        $before['root'] = array_diff_key($before['root'], $lifecycle);
        $after['root'] = array_diff_key($after['root'], $lifecycle);
        Source::assert($before === $after, 'evidencia conservada tras la reapertura');
        $tx->assertActive();

        return $result;
    }
}
