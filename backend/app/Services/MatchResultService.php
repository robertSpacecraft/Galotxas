<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\Notifications\MatchResultNotifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use InvalidArgumentException;

class MatchResultService
{
    private readonly MatchScoreRulesService $scoreRules;

    public function __construct(
        private readonly CompetitionWithdrawalGuard $mutationGuard,
        private readonly VenueOccupancyService $occupancy,
        private readonly GameMatchResultRevisionWriter $revisions,
        private readonly MatchParticipantTransaction $transaction,
        private readonly MatchWritePrecondition $preconditions,
        private readonly MatchResultNotifier $notifier,
        ?MatchScoreRulesService $scoreRules = null,
    ) {
        $this->scoreRules = $scoreRules ?? new MatchScoreRulesService;
    }

    public function getTargetScore(GameMatch $match): int
    {
        $match->loadMissing('round.category.championship');

        return $this->scoreRules->targetScore($match->round->category->championship->type);
    }

    public function validateScores(GameMatch $match, ?int $homeScore, ?int $awayScore, string $status): void
    {
        $statusesWithScores = [
            GameMatchStatus::SUBMITTED->value,
            GameMatchStatus::VALIDATED->value,
            GameMatchStatus::UNDER_REVIEW->value,
        ];

        if (in_array($status, ['scheduled', 'postponed', 'cancelled'], true)) {
            return;
        }

        if (! in_array($status, $statusesWithScores, true)) {
            throw new InvalidArgumentException('El estado del partido no es válido.');
        }

        $match->loadMissing('round.category.championship');
        $this->scoreRules->validate(
            $match->round->category->championship->type,
            $homeScore,
            $awayScore,
        );
    }

    public function resolveWinnerEntryId(GameMatch $match, int $homeScore, int $awayScore): int
    {
        return $homeScore > $awayScore
            ? $match->home_entry_id
            : $match->away_entry_id;
    }

    public function resolveConflict(
        GameMatch $match,
        int $homeScore,
        int $awayScore,
        User $admin,
        ?string $writePrecondition = null,
    ): GameMatch {
        $operationId = (string) Str::uuid();
        $resolved = $this->transaction->run(function () use ($match, $homeScore, $awayScore, $admin, $writePrecondition, $operationId): GameMatch {
            $lockedMatch = $this->mutationGuard->lockAndGuardMatch($match);
            $before = $this->revisions->before($lockedMatch);
            $this->preconditions->assertCurrent($lockedMatch, $writePrecondition);

            if ($lockedMatch->status !== GameMatchStatus::UNDER_REVIEW) {
                throw new InvalidArgumentException(
                    'Solo se pueden resolver partidos que estén en revisión.'
                );
            }

            $this->validateScores(
                $lockedMatch,
                $homeScore,
                $awayScore,
                GameMatchStatus::VALIDATED->value
            );

            $lockedMatch->update([
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'winner_entry_id' => $this->resolveWinnerEntryId(
                    $lockedMatch,
                    $homeScore,
                    $awayScore
                ),
                'status' => GameMatchStatus::VALIDATED->value,
                'validated_by' => $admin->id,
            ]);

            $this->revisions->append($lockedMatch, $before, 'conflict_resolved', $admin, operationId: $operationId);

            return $lockedMatch;
        });
        $this->notifier->disputeResolved((int) $resolved->id, $operationId, $admin, GameMatchStatus::VALIDATED);

        return $resolved;
    }

    public function updateFromAdmin(
        GameMatch $match,
        int $expectedCategoryId,
        CarbonInterface $scheduledAt,
        int $venueId,
        string $status,
        ?int $homeScore,
        ?int $awayScore,
        User $admin,
        ?string $writePrecondition = null,
    ): GameMatch {
        $operationId = (string) Str::uuid();
        $disputeResolved = $statusChanged = false;
        $updated = $this->transaction->run(function () use (
            $match,
            $expectedCategoryId,
            $scheduledAt,
            $venueId,
            $status,
            $homeScore,
            $awayScore,
            $admin,
            $writePrecondition,
            $operationId,
            &$disputeResolved,
            &$statusChanged,
        ): GameMatch {
            $lockedMatch = $this->mutationGuard->lockAndGuardMatch($match);

            if ((int) $lockedMatch->round->category_id !== $expectedCategoryId) {
                throw new InvalidArgumentException('El partido no pertenece a la categoría indicada.');
            }

            $before = $this->revisions->before($lockedMatch);
            $this->preconditions->assertCurrent($lockedMatch, $writePrecondition);
            $calendarBefore = ['scheduled_date' => $lockedMatch->getRawOriginal('scheduled_date'), 'venue_id' => $lockedMatch->venue_id];
            if (! in_array($status, ['scheduled', 'submitted', 'validated', 'under_review', 'postponed', 'cancelled'], true)
                || (! in_array($status, ['submitted', 'validated'], true) && ($homeScore !== null || $awayScore !== null))) {
                throw new InvalidArgumentException('El estado deportivo solicitado no es válido.');
            }

            if (in_array($status, [
                GameMatchStatus::SUBMITTED->value,
                GameMatchStatus::VALIDATED->value,
            ], true)) {
                $this->validateScores($lockedMatch, $homeScore, $awayScore, $status);
            }

            $this->occupancy->assertTargetCanBePersisted(
                $lockedMatch,
                $scheduledAt,
                $venueId,
                $status,
            );

            $updateData = [
                'scheduled_date' => $scheduledAt,
                'venue_id' => $venueId,
                'status' => $status,
            ];

            if ($status === GameMatchStatus::VALIDATED->value) {
                $updateData += [
                    'home_score' => $homeScore,
                    'away_score' => $awayScore,
                    'winner_entry_id' => $this->resolveWinnerEntryId(
                        $lockedMatch,
                        (int) $homeScore,
                        (int) $awayScore
                    ),
                    'submitted_by' => $lockedMatch->submitted_by ?? $admin->id,
                    'validated_by' => $admin->id,
                ];
            } elseif ($status === GameMatchStatus::SUBMITTED->value) {
                $updateData += [
                    'home_score' => $homeScore,
                    'away_score' => $awayScore,
                    'winner_entry_id' => null,
                    'submitted_by' => $admin->id,
                    'validated_by' => null,
                ];
            } else {
                $updateData += [
                    'home_score' => null,
                    'away_score' => null,
                    'winner_entry_id' => null,
                    'submitted_by' => null,
                    'validated_by' => null,
                ];
            }

            // D2: identical requested sporting values mean a calendar edit.
            if ($before['status'] === $status && $before['home_score'] === $homeScore && $before['away_score'] === $awayScore) {
                $updateData['submitted_by'] = $before['submitted_by'];
                $updateData['validated_by'] = $before['validated_by'];
                $updateData['winner_entry_id'] = $before['winner_entry_id'];
            }

            $expectedWinner = $status === 'validated'
                ? $this->resolveWinnerEntryId($lockedMatch, $homeScore, $awayScore)
                : null;
            if ($updateData['winner_entry_id'] !== $expectedWinner) {
                throw new InvalidArgumentException('El ganador no es coherente con el estado deportivo solicitado.');
            }

            $this->occupancy->withConflictTranslation(
                fn (): bool => $lockedMatch->update($updateData)
            );

            $event = $this->revisions->classify($before, $this->revisions->state($lockedMatch));
            if ($event !== null) {
                $this->revisions->append($lockedMatch, $before, $event, $admin, [
                    'calendar_before' => $calendarBefore,
                    'calendar_after' => ['scheduled_date' => $lockedMatch->getRawOriginal('scheduled_date'), 'venue_id' => $lockedMatch->venue_id],
                ], $operationId);
                $disputeResolved = $before['status'] === GameMatchStatus::UNDER_REVIEW->value
                    && $status !== GameMatchStatus::UNDER_REVIEW->value;
                $statusChanged = $before['status'] !== $status;
            }

            return $lockedMatch;
        }, exclusiveRoot: true);
        if ($disputeResolved) {
            $this->notifier->disputeResolved((int) $updated->id, $operationId, $admin, GameMatchStatus::from($status));
        } elseif ($statusChanged) {
            $this->notifier->statusChanged((int) $updated->id, $operationId, $admin, GameMatchStatus::from($status));
        }

        return $updated;
    }

    public function validateExistingResult(GameMatch $match, User $admin, ?string $writePrecondition = null): GameMatch
    {
        return $this->transaction->run(function () use ($match, $admin, $writePrecondition): GameMatch {
            $lockedMatch = $this->mutationGuard->lockAndGuardMatch($match);
            $before = $this->revisions->before($lockedMatch);
            $this->preconditions->assertCurrent($lockedMatch, $writePrecondition);

            if ($lockedMatch->home_score === null || $lockedMatch->away_score === null) {
                throw new InvalidArgumentException('No se puede validar un partido sin tanteo oficial.');
            }

            $this->validateScores(
                $lockedMatch,
                $lockedMatch->home_score,
                $lockedMatch->away_score,
                GameMatchStatus::VALIDATED->value
            );

            $lockedMatch->update([
                'winner_entry_id' => $this->resolveWinnerEntryId(
                    $lockedMatch,
                    $lockedMatch->home_score,
                    $lockedMatch->away_score
                ),
                'status' => GameMatchStatus::VALIDATED->value,
                'validated_by' => $admin->id,
            ]);

            $event = $this->revisions->classify($before, $this->revisions->state($lockedMatch));
            if ($event !== null) {
                $this->revisions->append($lockedMatch, $before, $event, $admin);
            }

            return $lockedMatch;
        });
    }
}
