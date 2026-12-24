<?php

namespace App\Services;

use App\Enums\OfficialResultCompetitionPart;
use App\Enums\OfficialResultStatus;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\NoCurrentLeagueOfficialResultException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CupCompetition\CupDrawReader;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use Carbon\CarbonImmutable;

class ReopenLeagueResultService
{
    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly OfficialResultLockService $locks,
        private readonly VerifyLeagueOfficialResult $verifier,
        private readonly OfficialResultActorSnapshotService $actorSnapshots,
        private readonly OfficialResultReopenReasonService $reasons,
        private readonly CupDrawReader $draws,
    ) {}

    public function reopen(
        Category|int $category,
        User $actor,
        string $reason,
        CategoryOfficialResult|int|null $expectedResult = null,
    ): CategoryOfficialResult {
        $expectedResultId = $expectedResult instanceof CategoryOfficialResult
            ? (int) $expectedResult->id
            : $expectedResult;

        return $this->transaction->run(function (CompetitionTransactionContext $tx) use ($category, $actor, $reason, $expectedResultId): CategoryOfficialResult {
            $categoryLock = $this->locks->lockCategoryAndCurrentOfficialResults($category);
            CategoryArchivedException::assertActive($categoryLock->category);
            $leagueResults = $categoryLock->currentOfficialResults
                ->filter(fn (CategoryOfficialResult $result): bool => $result->competition_part === OfficialResultCompetitionPart::LEAGUE)
                ->values();

            if ($leagueResults->count() !== 1) {
                if ($leagueResults->isEmpty()) {
                    throw new NoCurrentLeagueOfficialResultException;
                }

                throw new OfficialResultSourceIntegrityException('Existe más de un resultado League vigente.');
            }

            /** @var CategoryOfficialResult $result */
            $result = $leagueResults->first();
            if ($expectedResultId !== null && (int) $result->id !== $expectedResultId) {
                throw new OfficialResultConcurrencyConflictException;
            }
            $this->assertNoLiveCupDraw((int) $categoryLock->category->id);

            $identityLock = $this->locks->lockIdentitySources([], $actor);
            $actorName = $this->actorSnapshots->snapshot($identityLock->actor);
            $normalizedReason = $this->reasons->normalize($reason);
            $now = CarbonImmutable::now();

            $original = [
                'officialized_at' => $result->officialized_at?->format('Y-m-d H:i:s.u'),
                'officialized_by_user_id' => $result->officialized_by_user_id,
                'officialized_by_name_snapshot' => $result->officialized_by_name_snapshot,
                'source_digest' => $result->source_digest,
                'league_rows' => $result->leagueRows()->orderBy('id')->get()->map->getAttributes()->all(),
                'match_snapshots' => $result->matchSnapshots()->orderBy('id')->get()->map->getAttributes()->all(),
            ];

            $verified = $this->verifier->verifyStored($result->id, $tx->connection);
            $result->timestamps = $verified === null;
            $result->forceFill([
                'status' => OfficialResultStatus::REOPENED,
                'reopened_at' => $now,
                'reopened_by_user_id' => $identityLock->actor->id,
                'reopened_by_name_snapshot' => $actorName,
                'reopen_reason' => $normalizedReason,
            ])->save();
            $result->timestamps = true;

            $result->refresh();
            $result->load([
                'leagueRows' => fn ($query) => $query->orderBy('id'),
                'matchSnapshots' => fn ($query) => $query->orderBy('id'),
            ]);

            if (
                $result->status !== OfficialResultStatus::REOPENED
                || $result->getAttribute('current_slot') !== null
                || $result->reopened_at?->format('Y-m-d H:i:s') !== $now->format('Y-m-d H:i:s')
                || $result->reopened_by_user_id !== $identityLock->actor->id
                || $result->reopened_by_name_snapshot !== $actorName
                || $result->reopen_reason !== $normalizedReason
                || $result->officialized_at?->format('Y-m-d H:i:s.u') !== $original['officialized_at']
                || $result->officialized_by_user_id !== $original['officialized_by_user_id']
                || $result->officialized_by_name_snapshot !== $original['officialized_by_name_snapshot']
                || $result->source_digest !== $original['source_digest']
                || $result->leagueRows->map->getAttributes()->all() !== $original['league_rows']
                || $result->matchSnapshots->map->getAttributes()->all() !== $original['match_snapshots']
            ) {
                throw new OfficialResultSourceIntegrityException('La reapertura alteró evidencia histórica inmutable.');
            }

            if ($verified !== null) {
                $after = $this->verifier->verify($result->id, LeagueOfficialSourceV2::SCHEMA, connection: $tx->connection);
                $lifecycle = array_flip(['status', 'current_slot', 'reopened_at', 'reopened_by_user_id',
                    'reopened_by_name_snapshot', 'reopen_reason']);
                $verified['root'] = array_diff_key($verified['root'], $lifecycle);
                $after['root'] = array_diff_key($after['root'], $lifecycle);
                if ($verified !== $after) {
                    throw new OfficialResultSourceIntegrityException('La reapertura alteró evidencia histórica de Liga v2.');
                }
            }
            $tx->assertActive();

            return $result;
        });
    }

    /**
     * B4.1: a current Cup draw made from an official League version keeps that
     * version current. Historical draws of a deleted intact Cup do not block.
     * Pure v1 brackets keep their prior behaviour. Ambiguous evidence fails closed.
     */
    private function assertNoLiveCupDraw(int $categoryId): void
    {
        if ($this->draws->read($categoryId)['current'] !== null) {
            throw new CupParticipationException(
                'No se puede reabrir la Liga mientras exista un cuadro de Copa generado desde su clasificación oficial.',
                'league_reopen_cup_draw',
            );
        }
    }
}
