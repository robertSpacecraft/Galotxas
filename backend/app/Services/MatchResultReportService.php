<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
use App\Enums\MatchResultReportSide;
use App\Enums\MatchResultReportStatus;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\MatchResultReport;
use App\Models\Player;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MatchResultReportService
{
    public const CLOSED_MESSAGE = 'La organización cerró como incidencia los reportes de este partido. Un resultado genuino se registra por la vía administrativa.';

    public function __construct(
        protected MatchResultService $matchResultService,
        private readonly CompetitionWithdrawalGuard $mutationGuard,
        private readonly MatchParticipantTransaction $transaction,
        private readonly GameMatchResultRevisionWriter $revisions,
    ) {}

    public function submitReport(
        GameMatch $match,
        User $user,
        ?int $homeScore,
        ?int $awayScore,
        ?string $comment = null,
        bool $confirmOpposite = false,
    ): MatchResultReport {
        $player = $user->player;

        if (! $player) {
            throw new InvalidArgumentException('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        return $this->transaction->run(function () use ($match, $user, $player, $homeScore, $awayScore, $comment, $confirmOpposite) {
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

            $this->assertMatchAllowsReports($lockedMatch);

            $side = $this->resolvePlayerSide($lockedMatch, $player);

            /** @var MatchResultReport|null $sameSideReport */
            $sameSideReport = MatchResultReport::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $side->value)
                ->lockForUpdate()->first();

            $oppositeSide = $side === MatchResultReportSide::HOME
                ? MatchResultReportSide::AWAY
                : MatchResultReportSide::HOME;

            /** @var MatchResultReport|null $oppositeReport */
            $oppositeReport = MatchResultReport::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $oppositeSide->value)
                ->lockForUpdate()->first();

            // G0.4: closed orphan reports are never overwritten, paired or reused.
            $closedIds = collect([$sameSideReport, $oppositeReport])->filter()->map(fn (MatchResultReport $row): int => (int) $row->id)->sort()->values()->all();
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

            if ($confirmOpposite) {
                if ($oppositeReport === null) {
                    throw new InvalidArgumentException('Todavía no existe un reporte rival para confirmar.');
                }
                $homeScore = $oppositeReport->home_score;
                $awayScore = $oppositeReport->away_score;
            }
            $this->matchResultService->validateScores($lockedMatch, $homeScore, $awayScore, GameMatchStatus::SUBMITTED->value);

            try {
                /** @var MatchResultReport $report */
                $report = MatchResultReport::query()->create([
                    'game_match_id' => $lockedMatch->id,
                    'user_id' => $user->id,
                    'player_id' => $player->id,
                    'side' => $side->value,
                    'home_score' => $homeScore,
                    'away_score' => $awayScore,
                    'status' => MatchResultReportStatus::SUBMITTED->value,
                    'comment' => $comment,
                ]);
            } catch (QueryException $exception) {
                if (($exception->errorInfo[1] ?? null) !== 1062
                    || ! str_contains($exception->getMessage(), 'match_result_reports_game_match_id_side_unique')) {
                    throw $exception;
                }
                throw new InvalidArgumentException('Se ha producido un conflicto al guardar el reporte. Inténtalo de nuevo.');
            }

            // Releer reporte opuesto tras guardar, por si cambió dentro de la misma ventana lógica
            $oppositeReport = MatchResultReport::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $oppositeSide->value)
                ->lockForUpdate()->first();

            if (! $oppositeReport) {
                $lockedMatch->update([
                    'status' => GameMatchStatus::SUBMITTED->value,
                    'submitted_by' => $user->id,
                    'validated_by' => null,
                    'home_score' => null,
                    'away_score' => null,
                    'winner_entry_id' => null,
                ]);

                return $this->finish($lockedMatch, $before, 'report_submitted', $user, $report);
            }

            if ($report->hasSameScoresAs($oppositeReport)) {
                $report->update([
                    'status' => MatchResultReportStatus::VALIDATED->value,
                ]);

                $oppositeReport->update([
                    'status' => MatchResultReportStatus::VALIDATED->value,
                ]);

                $lockedMatch->update([
                    'home_score' => $report->home_score,
                    'away_score' => $report->away_score,
                    'winner_entry_id' => $this->matchResultService->resolveWinnerEntryId(
                        $lockedMatch,
                        (int) $report->home_score,
                        (int) $report->away_score
                    ),
                    'status' => GameMatchStatus::VALIDATED->value,
                    'submitted_by' => $oppositeReport->user_id,
                    'validated_by' => $user->id,
                ]);

                return $this->finish($lockedMatch, $before, 'reports_agreed', $user, $report);
            }

            $report->update([
                'status' => MatchResultReportStatus::CONFLICT->value,
            ]);

            $oppositeReport->update([
                'status' => MatchResultReportStatus::CONFLICT->value,
            ]);

            $lockedMatch->update([
                'home_score' => null,
                'away_score' => null,
                'winner_entry_id' => null,
                'status' => GameMatchStatus::UNDER_REVIEW->value,
                'submitted_by' => null,
                'validated_by' => null,
            ]);

            return $this->finish($lockedMatch, $before, 'reports_disagreed', $user, $report);
        });
    }

    private function finish(GameMatch $match, array $before, string $event, User $user, MatchResultReport $report): MatchResultReport
    {
        $this->revisions->append($match, $before, $event, $user, ['report_id' => (int) $report->id]);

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
