<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
use App\Enums\MatchResultReportSide;
use App\Enums\MatchResultReportStatus;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\MatchResultReport;
use App\Models\Player;
use App\Models\User;
use App\Services\Notifications\MatchResultNotifier;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class MatchResultReportService
{
    public const CLOSED_MESSAGE = 'La organización cerró como incidencia los reportes de este partido. Un resultado genuino se registra por la vía administrativa.';

    public const ORGANIZATION_MESSAGE = 'La organización debe establecer el resultado de este partido.';

    public const CONFIRMATION_MESSAGE = 'Confirma expresamente el tanteo: el resultado quedará validado de inmediato. Si no ves esa confirmación, recarga la página.';

    public const DISPUTE_MESSAGE = 'Este resultado no admite una discrepancia.';

    public const ESTABLISH = 'establish';

    public const ANSWER = 'answer';

    public const DISPUTE = 'dispute';

    public function __construct(
        protected MatchResultService $matchResultService,
        private readonly CompetitionWithdrawalGuard $mutationGuard,
        private readonly MatchParticipantTransaction $transaction,
        private readonly GameMatchResultRevisionWriter $revisions,
        private readonly MatchResultNotifier $notifier,
    ) {}

    /**
     * What a side may do with the result now. The writer calls it under the
     * match locks and the API workflow through availableAction(), so both share
     * one eligibility rule.
     *
     * @param  Collection<int, MatchResultReport>  $reports  every report of the match
     */
    private function eligibleAction(GameMatch $match, MatchResultReportSide $side, Collection $reports, bool $lock): ?string
    {
        $score = [$match->home_score, $match->away_score, $match->winner_entry_id];
        if ($match->status === GameMatchStatus::SCHEDULED) {
            return $reports->isEmpty() && array_filter([...$score, $match->submitted_by, $match->validated_by], fn ($value) => $value !== null) === []
                ? self::ESTABLISH : null;
        }

        $report = $reports->first();
        if ($reports->count() !== 1 || $report->side === $side
            || ! in_array($match->status, [GameMatchStatus::SUBMITTED, GameMatchStatus::VALIDATED], true)) {
            return null;
        }
        $head = $this->revisions->head($match, $this->revisions->state($match, $lock), $lock);

        if ($match->status === GameMatchStatus::VALIDATED) {
            return $report->status === MatchResultReportStatus::VALIDATED
                && GameMatchResultRevisionWriter::directReportId($head) === (int) $report->id
                && ! $this->hasLaterCupStage($match, $lock) ? self::DISPUTE : null;
        }

        // Pending reports of the former flow. One older than the journal has no revision.
        $pending = $report->status === MatchResultReportStatus::SUBMITTED && $score === [null, null, null]
            && $match->validated_by === null && (int) $match->submitted_by === (int) $report->user_id
            && ($head === null || ($head['event_kind'] === 'report_submitted'
                && GameMatchResultRevisionWriter::reportId($head) === (int) $report->id));

        return $pending ? self::ANSWER : null;
    }

    /**
     * Read projection for the API. An incoherent journal or a write guard that
     * would reject the dispute never offers an action.
     *
     * @param  Collection<int, MatchResultReport>  $reports
     */
    public function availableAction(GameMatch $match, MatchResultReportSide $side, Collection $reports): ?string
    {
        try {
            $action = $this->eligibleAction($match, $side, $reports, lock: false);

            return $action === self::DISPUTE && ! $this->mutationGuard->allowsMatchForRead($match) ? null : $action;
        } catch (ResultRevisionIntegrityException|OfficialResultSourceIntegrityException) {
            return null;
        }
    }

    /**
     * Without $confirmOpposite: establish the result of an untouched match
     * ($confirmed is mandatory), or answer a pending report of the former flow.
     */
    public function submitReport(
        GameMatch $match,
        User $user,
        ?int $homeScore,
        ?int $awayScore,
        ?string $comment = null,
        bool $confirmOpposite = false,
        bool $confirmed = false,
    ): MatchResultReport {
        return $this->write($match, $user, function (GameMatch $lockedMatch, array $before, Player $player, MatchResultReportSide $side, ?MatchResultReport $oppositeReport, ?string $action, string $operationId) use ($user, $homeScore, $awayScore, $comment, $confirmOpposite, $confirmed): MatchResultReport {
            if ($confirmOpposite && $oppositeReport === null) {
                throw new InvalidArgumentException('Todavía no existe un reporte rival para confirmar.');
            }
            if (! in_array($action, [self::ESTABLISH, self::ANSWER], true)) {
                throw new InvalidArgumentException(self::ORGANIZATION_MESSAGE);
            }

            if ($action === self::ESTABLISH) {
                $this->matchResultService->validateScores($lockedMatch, $homeScore, $awayScore, GameMatchStatus::VALIDATED->value);
                if (! $confirmed) {
                    throw ValidationException::withMessages(['confirmed' => self::CONFIRMATION_MESSAGE]);
                }
                $report = $this->createReport($lockedMatch, $user, $player, $side, $homeScore, $awayScore, MatchResultReportStatus::VALIDATED, $comment);
                // The author alone validates: no rival confirmation is simulated.
                $this->validateMatch($lockedMatch, $report, $user->id, $user->id);

                return $this->finish($lockedMatch, $before, 'report_submitted', $user, $report, $operationId);
            }

            // Establishing a result is never reinterpreted as an answer to a rival report.
            if ($confirmed) {
                throw new InvalidArgumentException('El rival ya ha comunicado un resultado. Recarga el partido para confirmarlo o discrepar.');
            }
            if ($confirmOpposite) {
                $homeScore = $oppositeReport->home_score;
                $awayScore = $oppositeReport->away_score;
            }
            $this->matchResultService->validateScores($lockedMatch, $homeScore, $awayScore, GameMatchStatus::SUBMITTED->value);
            $report = $this->createReport($lockedMatch, $user, $player, $side, $homeScore, $awayScore, MatchResultReportStatus::SUBMITTED, $comment);

            if (! $report->hasSameScoresAs($oppositeReport)) {
                return $this->openConflict($lockedMatch, $before, $user, $report, $oppositeReport, $operationId);
            }

            $report->update(['status' => MatchResultReportStatus::VALIDATED->value]);
            $oppositeReport->update(['status' => MatchResultReportStatus::VALIDATED->value]);
            $this->validateMatch($lockedMatch, $report, $oppositeReport->user_id, $user->id);

            return $this->finish($lockedMatch, $before, 'reports_agreed', $user, $report, $operationId);
        });
    }

    /** Explicit disagreement of the rival side with a directly validated result. */
    public function disputeResult(GameMatch $match, User $user, int $homeScore, int $awayScore, ?string $comment = null): MatchResultReport
    {
        return $this->write($match, $user, function (GameMatch $lockedMatch, array $before, Player $player, MatchResultReportSide $side, ?MatchResultReport $oppositeReport, ?string $action, string $operationId) use ($user, $homeScore, $awayScore, $comment): MatchResultReport {
            if ($action !== self::DISPUTE) {
                throw new InvalidArgumentException(self::DISPUTE_MESSAGE);
            }
            $this->matchResultService->validateScores($lockedMatch, $homeScore, $awayScore, GameMatchStatus::UNDER_REVIEW->value);
            if ($homeScore === $oppositeReport->home_score && $awayScore === $oppositeReport->away_score) {
                throw new InvalidArgumentException('El tanteo coincide con el resultado validado: no hay discrepancia que comunicar.');
            }
            $report = $this->createReport($lockedMatch, $user, $player, $side, $homeScore, $awayScore, MatchResultReportStatus::SUBMITTED, $comment);

            return $this->openConflict($lockedMatch, $before, $user, $report, $oppositeReport, $operationId);
        }, dispute: true);
    }

    /**
     * Shared participant boundary: category-first locks, mutation guards,
     * verified journal, authorship and one immutable report per side.
     *
     * @param  Closure(GameMatch, array, Player, MatchResultReportSide, ?MatchResultReport, ?string, string): MatchResultReport  $operation
     */
    private function write(GameMatch $match, User $user, Closure $operation, bool $dispute = false): MatchResultReport
    {
        $player = $user->player;

        if (! $player) {
            throw new InvalidArgumentException('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        $operationId = (string) Str::uuid();
        $report = $this->transaction->run(function () use ($match, $player, $operation, $dispute, $operationId): MatchResultReport {
            $lockedMatch = $this->mutationGuard->lockAndGuardMatch($match);
            $before = $this->revisions->before($lockedMatch);

            $lockedMatch->load([
                'homeEntry' => fn ($query) => $query->lockForUpdate(),
                'homeEntry.player' => fn ($query) => $query->lockForUpdate(),
                'homeEntry.team' => fn ($query) => $query->lockForUpdate(),
                'homeEntry.team.players' => fn ($query) => $query->lockForUpdate(),
                'awayEntry' => fn ($query) => $query->lockForUpdate(),
                'awayEntry.player' => fn ($query) => $query->lockForUpdate(),
                'awayEntry.team' => fn ($query) => $query->lockForUpdate(),
                'awayEntry.team.players' => fn ($query) => $query->lockForUpdate(),
            ]);

            if (! $dispute) {
                $this->assertMatchAllowsReports($lockedMatch);
            }

            $side = $this->resolvePlayerSide($lockedMatch, $player);
            $sameSideReport = $this->lockedReport($lockedMatch, $side);
            $oppositeReport = $this->lockedReport($lockedMatch, $side === MatchResultReportSide::HOME
                ? MatchResultReportSide::AWAY
                : MatchResultReportSide::HOME);
            $reports = collect([$sameSideReport, $oppositeReport])->filter()->values();

            // G0.4: closed orphan reports are never overwritten, paired or reused.
            $closedIds = $reports->map(fn (MatchResultReport $row): int => (int) $row->id)->sort()->values()->all();
            if ($closedIds !== [] && DB::table('league_incident_resolutions')->whereIn('result_report_id', $closedIds)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
                throw new InvalidArgumentException(self::CLOSED_MESSAGE);
            }

            if ($sameSideReport) {
                if ((int) $sameSideReport->player_id === (int) $player->id) {
                    throw new InvalidArgumentException('Ya has enviado un reporte para este partido.');
                }

                throw new InvalidArgumentException('Tu lado ya ha enviado un reporte para este partido.');
            }

            return $operation($lockedMatch, $before, $player, $side, $oppositeReport,
                $this->eligibleAction($lockedMatch, $side, $reports, lock: true), $operationId);
        });

        // Every accepted operation either validates the match or opens a dispute.
        match ($report->status) {
            MatchResultReportStatus::VALIDATED => $this->notifier->resultRecorded((int) $match->id, $operationId, $user),
            MatchResultReportStatus::CONFLICT => $this->notifier->resultDisputed((int) $match->id, $operationId, $user),
            default => null,
        };

        return $report;
    }

    private function lockedReport(GameMatch $match, MatchResultReportSide $side): ?MatchResultReport
    {
        return MatchResultReport::query()
            ->where('game_match_id', $match->id)
            ->where('side', $side->value)
            ->lockForUpdate()->first();
    }

    private function createReport(
        GameMatch $match,
        User $user,
        Player $player,
        MatchResultReportSide $side,
        int $homeScore,
        int $awayScore,
        MatchResultReportStatus $status,
        ?string $comment,
    ): MatchResultReport {
        try {
            return MatchResultReport::query()->create([
                'game_match_id' => $match->id,
                'user_id' => $user->id,
                'player_id' => $player->id,
                'side' => $side->value,
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'status' => $status->value,
                'comment' => $comment,
            ]);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062
                || ! str_contains($exception->getMessage(), 'match_result_reports_game_match_id_side_unique')) {
                throw $exception;
            }
            throw new InvalidArgumentException('Se ha producido un conflicto al guardar el reporte. Inténtalo de nuevo.');
        }
    }

    private function validateMatch(GameMatch $match, MatchResultReport $report, int $submittedBy, int $validatedBy): void
    {
        $match->update([
            'home_score' => $report->home_score,
            'away_score' => $report->away_score,
            'winner_entry_id' => $this->matchResultService->resolveWinnerEntryId(
                $match,
                (int) $report->home_score,
                (int) $report->away_score
            ),
            'status' => GameMatchStatus::VALIDATED->value,
            'submitted_by' => $submittedBy,
            'validated_by' => $validatedBy,
        ]);
    }

    private function openConflict(GameMatch $match, array $before, User $user, MatchResultReport $report, MatchResultReport $oppositeReport, string $operationId): MatchResultReport
    {
        $report->update(['status' => MatchResultReportStatus::CONFLICT->value]);
        $oppositeReport->update(['status' => MatchResultReportStatus::CONFLICT->value]);

        $match->update([
            'home_score' => null,
            'away_score' => null,
            'winner_entry_id' => null,
            'status' => GameMatchStatus::UNDER_REVIEW->value,
            'submitted_by' => null,
            'validated_by' => null,
        ]);

        return $this->finish($match, $before, 'reports_disagreed', $user, $report, $operationId);
    }

    /** Includes legacy brackets, which have no accredited draw for the shared guard to find. */
    private function hasLaterCupStage(GameMatch $match, bool $lock): bool
    {
        if (($match->round->type !== 'cup' && $match->round->phase !== 'cup') || in_array($match->round->stage, ['final', 'third_place'], true)) {
            return false;
        }
        $later = DB::table('rounds')->where('category_id', $match->round->category_id)
            ->where(fn ($query) => $query->where('type', 'cup')->orWhere('phase', 'cup'))
            ->whereIn('stage', ['final', 'third_place'])->orderBy('id');

        return ($lock ? $later->lockForUpdate() : $later)->first(['id']) !== null;
    }

    private function finish(GameMatch $match, array $before, string $event, User $user, MatchResultReport $report, string $operationId): MatchResultReport
    {
        $this->revisions->append($match, $before, $event, $user, ['report_id' => (int) $report->id], $operationId);

        return $report->load(['user', 'player']);
    }

    protected function assertMatchAllowsReports(GameMatch $match): void
    {
        if (
            $match->status === GameMatchStatus::VALIDATED
            || $match->status === GameMatchStatus::CANCELLED
            || $match->status === GameMatchStatus::POSTPONED
            || $match->status === GameMatchStatus::UNDER_REVIEW
        ) {
            throw new InvalidArgumentException('Este partido no admite nuevos reportes.');
        }
    }

    protected function resolvePlayerSide(GameMatch $match, Player $player): MatchResultReportSide
    {
        if ($this->entryContainsPlayer($match->homeEntry, $player)) {
            return MatchResultReportSide::HOME;
        }

        if ($this->entryContainsPlayer($match->awayEntry, $player)) {
            return MatchResultReportSide::AWAY;
        }

        throw new InvalidArgumentException('El jugador no participa en este partido.');
    }

    protected function entryContainsPlayer(?CategoryEntry $entry, Player $player): bool
    {
        if (! $entry) {
            return false;
        }

        if ($entry->entry_type === 'player') {
            return (int) $entry->player_id === (int) $player->id;
        }

        if ($entry->entry_type === 'team') {
            return $entry->team !== null
                && $entry->team->players->contains(
                    fn (Player $teamPlayer): bool => (int) $teamPlayer->id === (int) $player->id
                );
        }

        return false;
    }
}
