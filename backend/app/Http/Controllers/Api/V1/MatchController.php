<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\GameMatchStatus;
use App\Enums\MatchRescheduleRequestStatus;
use App\Enums\MatchResultReportSide;
use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ConfirmMatchRescheduleRequest;
use App\Http\Requests\Api\ConfirmMatchResultRequest;
use App\Http\Requests\Api\DisputeMatchResultRequest;
use App\Http\Requests\Api\SubmitMatchRescheduleRequest;
use App\Http\Requests\Api\SubmitMatchResultRequest;
use App\Http\Resources\MatchRescheduleRequestResource;
use App\Http\Resources\ParticipantMatchResource;
use App\Http\Resources\ParticipantMatchResultReportResource;
use App\Http\Resources\PendingMatchActionResource;
use App\Http\Resources\PublicMatchResource;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\MatchResultReport;
use App\Models\Player;
use App\Services\CupCompetition\CupMatchSportingState;
use App\Services\LeagueCompetition\LeagueMatchWithdrawalState;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MatchController extends Controller
{
    use ApiResponse;

    public function show(GameMatch $gameMatch): JsonResponse
    {
        return DB::transaction(function () use ($gameMatch): JsonResponse {
            $gameMatch = CupMatchSportingState::select(GameMatch::query())->findOrFail($gameMatch->id);
            abort_unless($gameMatch->isEffectivelyPublic(), 404);

            $gameMatch->load([
                'homeEntry.player.user',
                'homeEntry.player.publicIdentityAuthorizations',
                'homeEntry.team.players.user',
                'awayEntry.player.user',
                'awayEntry.player.publicIdentityAuthorizations',
                'awayEntry.team.players.user',
                'winnerEntry.player.user',
                'winnerEntry.player.publicIdentityAuthorizations',
                'winnerEntry.team.players.user',
                'venue',
                'round.category.championship.season',
            ]);

            return $this->successResponse(
                new PublicMatchResource($gameMatch)
            );
        });
    }

    public function myMatches(Request $request): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => $this->readMyMatches($request));
    }

    private function readMyMatches(Request $request): JsonResponse
    {
        $user = $request->user();
        $player = $user?->player;

        if (! $player) {
            return $this->errorResponse('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:scheduled,submitted,validated,under_review,postponed,cancelled'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'championship_id' => ['nullable', 'integer', 'exists:championships,id'],
        ]);

        $query = $this->basePlayerMatchesQuery($player);

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['category_id'])) {
            $query->whereHas('round', function ($roundQuery) use ($validated) {
                $roundQuery->where('category_id', $validated['category_id']);
            });
        }

        if (! empty($validated['championship_id'])) {
            $query->whereHas('round.category', function ($categoryQuery) use ($validated) {
                $categoryQuery->where('championship_id', $validated['championship_id']);
            });
        }

        $matches = $query
            ->orderBy('scheduled_date')
            ->orderBy('id')
            ->get();

        return $this->successResponse(
            ParticipantMatchResource::collection($matches)
        );
    }

    public function pendingActions(Request $request, MatchResultReportService $matchResultReportService): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => $this->readPendingActions($request, $matchResultReportService));
    }

    private function readPendingActions(Request $request, MatchResultReportService $matchResultReportService): JsonResponse
    {
        $user = $request->user();
        $player = $user?->player;

        if (! $player) {
            return $this->successResponse([]);
        }

        $matches = $this->basePlayerMatchesQuery($player)
            ->whereHas('round.category', fn ($query) => $query->whereNull('archived_at'))
            ->with('resultReports')
            ->orderBy('scheduled_date')
            ->orderBy('id')
            ->get();

        $actions = collect();
        $reports = $matches->pluck('resultReports')->flatten();
        $closedIds = $this->closedReportIds($reports);
        $closedReportMatches = $reports->filter(fn (MatchResultReport $report): bool => $closedIds->contains((int) $report->id))
            ->mapWithKeys(fn (MatchResultReport $report): array => [(int) $report->game_match_id => true])->all();

        foreach ($matches as $match) {
            $userSide = $this->resolvePlayerSide($match, $player);

            if ($userSide === null || CupMatchSportingState::isResolved($match)) {
                continue;
            }

            // G0.5b-FIX M02: the report writer rejects any submission while a
            // report of the fixture is closed as an incident.
            if (isset($closedReportMatches[$match->id])) {
                continue;
            }

            if ($match->status === GameMatchStatus::UNDER_REVIEW) {
                $actions->push([
                    'type' => 'under_review',
                    'match' => $match,
                ]);

                continue;
            }

            // Closed matches ask nothing: disputing a validated result is optional.
            if (! in_array($match->status, [GameMatchStatus::SCHEDULED, GameMatchStatus::SUBMITTED], true)) {
                continue;
            }

            $type = match ($matchResultReportService->availableAction($match, $userSide, $match->resultReports)) {
                MatchResultReportService::ESTABLISH => 'submit_result',
                MatchResultReportService::ANSWER => 'confirm_result',
                default => null,
            };

            if ($type !== null) {
                $actions->push(['type' => $type, 'match' => $match]);
            }
        }

        return $this->successResponse(
            PendingMatchActionResource::collection($actions->values())
        );
    }

    public function workflow(Request $request, GameMatch $gameMatch, MatchResultReportService $matchResultReportService): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => $this->readWorkflow($request, $gameMatch, $matchResultReportService));
    }

    private function readWorkflow(Request $request, GameMatch $gameMatch, MatchResultReportService $matchResultReportService): JsonResponse
    {
        $gameMatch = CupMatchSportingState::select(GameMatch::query())->findOrFail($gameMatch->id);
        $gameMatch->load([
            'homeEntry.player.user',
            'homeEntry.team.players.user',
            'awayEntry.player.user',
            'awayEntry.team.players.user',
            'winnerEntry.player.user',
            'winnerEntry.team.players.user',
            'venue',
            'round.category.championship.season',
        ]);

        $user = $request->user();
        $player = $user?->player;

        $userSide = null;
        $participates = false;

        if ($player) {
            $userSide = $this->resolvePlayerSide($gameMatch, $player);
            $participates = $userSide !== null;
        }

        if (! $participates) {
            abort_unless($gameMatch->isEffectivelyPublic(), 404);
        }

        $myReport = null;
        $oppositeReport = null;
        $sameSideReportByTeammate = null;
        $canReport = false;
        $canDispute = false;
        $blockedReason = null;

        if ($participates && $userSide !== null) {
            $gameMatch->load('resultReports');

            $myReport = $gameMatch->resultReports
                ->first(fn ($report) => $report->side === $userSide
                    && (int) $report->player_id === (int) $player->id
                );

            $sameSideReportByTeammate = $gameMatch->resultReports
                ->first(fn ($report) => $report->side === $userSide
                    && (int) $report->player_id !== (int) $player->id
                );

            $oppositeSide = $userSide === MatchResultReportSide::HOME
                ? MatchResultReportSide::AWAY
                : MatchResultReportSide::HOME;

            $oppositeReport = $gameMatch->resultReports
                ->first(fn ($report) => $report->side === $oppositeSide);

            // G0.5b-FIX M02/M03: a report closed as an incident is immutable
            // evidence; it is neither offered for confirmation nor republished.
            $closedReports = $this->closedReportIds($gameMatch->resultReports);
            [$myReport, $sameSideReportByTeammate, $oppositeReport] = array_map(
                fn (?MatchResultReport $report): ?MatchResultReport => $report !== null && $closedReports->contains((int) $report->id) ? null : $report,
                [$myReport, $sameSideReportByTeammate, $oppositeReport],
            );

            if (CupMatchSportingState::isResolved($gameMatch)) {
                $blockedReason = 'cup_match_resolved';
            } elseif (LeagueMatchWithdrawalState::project($gameMatch) !== null) {
                $blockedReason = 'league_withdrawal';
                // The withdrawal resolves the fixture: scores and comments of
                // its earlier reports are not presented again.
                [$myReport, $sameSideReportByTeammate, $oppositeReport] = [null, null, null];
            } elseif ($gameMatch->round?->category?->archived_at !== null) {
                $blockedReason = 'category_archived';
            } elseif (
                $gameMatch->status === GameMatchStatus::VALIDATED
                || $gameMatch->status === GameMatchStatus::CANCELLED
                || $gameMatch->status === GameMatchStatus::POSTPONED
            ) {
                $blockedReason = 'match_closed';
                $canDispute = $closedReports->isEmpty() && $matchResultReportService->availableAction(
                    $gameMatch, $userSide, $gameMatch->resultReports,
                ) === MatchResultReportService::DISPUTE;
            } elseif ($gameMatch->status === GameMatchStatus::UNDER_REVIEW) {
                $blockedReason = 'under_review';
            } else {
                if ($closedReports->isNotEmpty()) {
                    $blockedReason = 'incident_closed';
                } elseif ($myReport !== null) {
                    $blockedReason = 'already_reported_by_you';
                } elseif ($sameSideReportByTeammate !== null) {
                    $blockedReason = 'already_reported_by_teammate';
                } else {
                    $canReport = $matchResultReportService->availableAction($gameMatch, $userSide, $gameMatch->resultReports) !== null;
                    // Administrative provisional score, or reports of a match reset by the organization.
                    $blockedReason = $canReport ? null : 'organization_required';
                }
            }
        }

        return $this->successResponse([
            'match' => $participates
                ? new ParticipantMatchResource($gameMatch)
                : new PublicMatchResource($gameMatch),
            'workflow' => [
                'participates' => $participates,
                'user_side' => $userSide?->value,
                'can_report' => $canReport,
                'can_dispute' => $canDispute,
                'blocked_reason' => $blockedReason,
                'my_report' => $myReport ? new ParticipantMatchResultReportResource($myReport) : null,
                'same_side_report_by_teammate' => $sameSideReportByTeammate
                    ? new ParticipantMatchResultReportResource($sameSideReportByTeammate)
                    : null,
                'opposite_report' => $oppositeReport
                    ? new ParticipantMatchResultReportResource($oppositeReport)
                    : null,
                'match_status' => $gameMatch->status?->value,
            ],
        ]);
    }

    public function submitResult(
        SubmitMatchResultRequest $request,
        GameMatch $gameMatch,
        MatchResultReportService $matchResultReportService
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $report = $matchResultReportService->submitReport(
                $gameMatch,
                $request->user(),
                $validated['home_score'],
                $validated['away_score'],
                $validated['comment'] ?? null,
                confirmed: (bool) ($validated['confirmed'] ?? false),
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage());
        }

        return $this->buildSubmissionResponse($gameMatch, $report);
    }

    public function disputeResult(
        DisputeMatchResultRequest $request,
        GameMatch $gameMatch,
        MatchResultReportService $matchResultReportService
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $report = $matchResultReportService->disputeResult(
                $gameMatch,
                $request->user(),
                (int) $validated['home_score'],
                (int) $validated['away_score'],
                $validated['comment'] ?? null,
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage());
        }

        return $this->buildSubmissionResponse($gameMatch, $report);
    }

    public function confirmResult(
        ConfirmMatchResultRequest $request,
        GameMatch $gameMatch,
        MatchResultReportService $matchResultReportService
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $report = $matchResultReportService->submitReport(
                $gameMatch,
                $request->user(),
                null,
                null,
                $validated['comment'] ?? null,
                confirmOpposite: true,
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage());
        }

        return $this->buildSubmissionResponse($gameMatch, $report);
    }

    protected function buildSubmissionResponse(GameMatch $gameMatch, MatchResultReport $report): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => $this->readSubmissionResponse($gameMatch, $report));
    }

    private function readSubmissionResponse(GameMatch $gameMatch, MatchResultReport $report): JsonResponse
    {
        $gameMatch = CupMatchSportingState::select(GameMatch::query())->with([
            'homeEntry.player.user',
            'homeEntry.team.players.user',
            'awayEntry.player.user',
            'awayEntry.team.players.user',
            'winnerEntry.player.user',
            'winnerEntry.team.players.user',
            'venue',
            'round.category.championship.season',
            'resultReports',
        ])->findOrFail($gameMatch->id);

        $oppositeSide = $report->side === MatchResultReportSide::HOME
            ? MatchResultReportSide::AWAY
            : MatchResultReportSide::HOME;

        $oppositeReport = $gameMatch->resultReports
            ->first(fn ($item) => $item->side === $oppositeSide);

        return $this->successResponse(
            [
                'match' => new ParticipantMatchResource($gameMatch),
                'report' => new ParticipantMatchResultReportResource($report->fresh()),
                'opposite_report' => $oppositeReport
                    ? new ParticipantMatchResultReportResource($oppositeReport)
                    : null,
            ],
            $this->resolveResponseMessage($gameMatch)
        );
    }

    protected function resolveResponseMessage(GameMatch $gameMatch): string
    {
        return match ($gameMatch->status) {
            GameMatchStatus::VALIDATED => 'Resultado validado correctamente.',
            GameMatchStatus::UNDER_REVIEW => 'Se ha detectado una discrepancia. El partido queda en revisión.',
            GameMatchStatus::SUBMITTED => 'Resultado enviado correctamente. Pendiente de validación por el rival.',
            default => 'Operación completada correctamente.',
        };
    }

    protected function basePlayerMatchesQuery(Player $player)
    {
        return CupMatchSportingState::select(GameMatch::query())
            ->with([
                'homeEntry.player.user',
                'homeEntry.team.players.user',
                'awayEntry.player.user',
                'awayEntry.team.players.user',
                'winnerEntry.player.user',
                'winnerEntry.team.players.user',
                'venue',
                'round.category.championship.season',
            ])
            ->where(function ($query) use ($player) {
                $query
                    ->whereHas('homeEntry', function ($subQuery) use ($player) {
                        $subQuery->where(function ($entryQuery) use ($player) {
                            $entryQuery
                                ->where(function ($playerEntryQuery) use ($player) {
                                    $playerEntryQuery
                                        ->where('entry_type', 'player')
                                        ->where('player_id', $player->id);
                                })
                                ->orWhere(function ($teamEntryQuery) use ($player) {
                                    $teamEntryQuery
                                        ->where('entry_type', 'team')
                                        ->whereHas('team.players', function ($teamPlayersQuery) use ($player) {
                                            $teamPlayersQuery->where('players.id', $player->id);
                                        });
                                });
                        });
                    })
                    ->orWhereHas('awayEntry', function ($subQuery) use ($player) {
                        $subQuery->where(function ($entryQuery) use ($player) {
                            $entryQuery
                                ->where(function ($playerEntryQuery) use ($player) {
                                    $playerEntryQuery
                                        ->where('entry_type', 'player')
                                        ->where('player_id', $player->id);
                                })
                                ->orWhere(function ($teamEntryQuery) use ($player) {
                                    $teamEntryQuery
                                        ->where('entry_type', 'team')
                                        ->whereHas('team.players', function ($teamPlayersQuery) use ($player) {
                                            $teamPlayersQuery->where('players.id', $player->id);
                                        });
                                });
                        });
                    });
            });
    }

    /**
     * Report IDs closed by a League incident resolution (G0.4), read in the
     * caller's transaction.
     *
     * @return Collection<int, int>
     */
    private function closedReportIds(iterable $reports): Collection
    {
        $ids = collect($reports)->map(fn (MatchResultReport $report): int => (int) $report->id)->all();

        return $ids === [] ? collect() : DB::table('league_incident_resolutions')->whereIn('result_report_id', $ids)
            ->pluck('result_report_id')->map(fn ($id): int => (int) $id);
    }

    protected function resolvePlayerSide(GameMatch $gameMatch, Player $player): ?MatchResultReportSide
    {
        if ($this->entryContainsPlayer($gameMatch->homeEntry, $player)) {
            return MatchResultReportSide::HOME;
        }

        if ($this->entryContainsPlayer($gameMatch->awayEntry, $player)) {
            return MatchResultReportSide::AWAY;
        }

        return null;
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

    public function rescheduleWorkflow(Request $request, GameMatch $gameMatch): JsonResponse
    {
        return DB::transaction(fn (): JsonResponse => $this->readRescheduleWorkflow($request, $gameMatch));
    }

    private function readRescheduleWorkflow(Request $request, GameMatch $gameMatch): JsonResponse
    {
        $gameMatch = CupMatchSportingState::select(GameMatch::query())->findOrFail($gameMatch->id);
        $user = $request->user();
        $player = $user?->player;

        if (! $player) {
            return $this->errorResponse('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        $gameMatch->load([
            'homeEntry.player',
            'homeEntry.team.players',
            'awayEntry.player',
            'awayEntry.team.players',
        ]);

        $userSide = $this->resolvePlayerSide($gameMatch, $player);

        if ($userSide === null) {
            return $this->errorResponse('El jugador no participa en este partido.');
        }

        $gameMatch->loadMissing([
            'homeEntry.player.user',
            'homeEntry.team.players.user',
            'awayEntry.player.user',
            'awayEntry.team.players.user',
            'venue',
            'round.category.championship.season',
            'rescheduleRequests.requestedVenue',
        ]);

        $myRequest = $gameMatch->rescheduleRequests->first(fn ($item) => $item->side === $userSide
            && (int) $item->player_id === (int) $player->id
        );

        $sameSideRequestByTeammate = $gameMatch->rescheduleRequests->first(fn ($item) => $item->side === $userSide
            && (int) $item->player_id !== (int) $player->id
        );

        $oppositeSide = $userSide === MatchResultReportSide::HOME
            ? MatchResultReportSide::AWAY
            : MatchResultReportSide::HOME;

        $oppositeRequest = $gameMatch->rescheduleRequests->first(fn ($item) => $item->side === $oppositeSide
        );

        // G0.5b-FIX M02: the request writer rejects new, modified and confirmed
        // requests while any request of the fixture is closed as an incident.
        $closedRequests = $gameMatch->rescheduleRequests->isEmpty() ? collect() : DB::table('league_incident_resolutions')
            ->whereIn('reschedule_request_id', $gameMatch->rescheduleRequests->modelKeys())->pluck('reschedule_request_id')->map(fn ($id): int => (int) $id);
        [$myRequest, $sameSideRequestByTeammate, $oppositeRequest] = array_map(
            fn ($request) => $request !== null && $closedRequests->contains((int) $request->id) ? null : $request,
            [$myRequest, $sameSideRequestByTeammate, $oppositeRequest],
        );

        $canSubmit = false;
        $canConfirm = false;
        $blockedReason = null;

        if (CupMatchSportingState::isResolved($gameMatch)) {
            $blockedReason = 'cup_match_resolved';
        } elseif (LeagueMatchWithdrawalState::project($gameMatch) !== null) {
            $blockedReason = 'league_withdrawal';
        } elseif ($gameMatch->round?->category?->archived_at !== null) {
            $blockedReason = 'category_archived';
        } elseif (
            $gameMatch->status === GameMatchStatus::VALIDATED
            || $gameMatch->status === GameMatchStatus::CANCELLED
            || $gameMatch->status === GameMatchStatus::POSTPONED
            || $gameMatch->status === GameMatchStatus::UNDER_REVIEW
        ) {
            $blockedReason = 'match_closed_for_reschedule';
        } elseif ($closedRequests->isNotEmpty()) {
            $blockedReason = 'incident_closed';
        } elseif ($sameSideRequestByTeammate !== null) {
            $blockedReason = 'already_requested_by_teammate';
        } elseif ($myRequest !== null) {
            if (
                $myRequest->status === MatchRescheduleRequestStatus::SUBMITTED
                && $oppositeRequest === null
            ) {
                $canSubmit = true;
            } else {
                $blockedReason = 'already_requested_by_you';
            }
        } elseif ($oppositeRequest !== null) {
            $canConfirm = true;
        } else {
            $canSubmit = true;
        }

        return $this->successResponse([
            'match' => new ParticipantMatchResource($gameMatch),
            'workflow' => [
                'user_side' => $userSide->value,
                'can_submit' => $canSubmit,
                'can_confirm' => $canConfirm,
                'blocked_reason' => $blockedReason,
                'my_request' => $myRequest ? new MatchRescheduleRequestResource($myRequest) : null,
                'same_side_request_by_teammate' => $sameSideRequestByTeammate ? new MatchRescheduleRequestResource($sameSideRequestByTeammate) : null,
                'opposite_request' => $oppositeRequest ? new MatchRescheduleRequestResource($oppositeRequest) : null,
                'match_status' => $gameMatch->status?->value,
            ],
        ]);
    }

    public function requestReschedule(
        SubmitMatchRescheduleRequest $request,
        GameMatch $gameMatch,
        MatchRescheduleRequestService $matchRescheduleRequestService
    ): JsonResponse {
        $validated = $request->validated();

        try {
            $rescheduleRequest = $matchRescheduleRequestService->submitRequest(
                $gameMatch,
                $request->user(),
                $validated['scheduled_date'],
                $validated['scheduled_time'],
                (int) $validated['venue_id'],
                $validated['comment'] ?? null
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage());
        }

        return $this->successResponse(
            new MatchRescheduleRequestResource($rescheduleRequest),
            'Solicitud de reprogramación enviada correctamente.'
        );
    }

    public function confirmReschedule(
        ConfirmMatchRescheduleRequest $request,
        GameMatch $gameMatch,
        MatchRescheduleRequestService $matchRescheduleRequestService
    ): JsonResponse {
        try {
            $rescheduleRequest = $matchRescheduleRequestService->confirmRequest(
                $gameMatch,
                $request->user()
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage());
        }

        $gameMatch = CupMatchSportingState::select(GameMatch::query())->with([
            'homeEntry.player.user',
            'homeEntry.team.players.user',
            'awayEntry.player.user',
            'awayEntry.team.players.user',
            'venue',
            'round.category.championship.season',
        ])->findOrFail($gameMatch->id);

        return $this->successResponse(
            [
                'match' => new ParticipantMatchResource($gameMatch),
                'request' => new MatchRescheduleRequestResource($rescheduleRequest),
            ],
            'Reprogramación confirmada correctamente.'
        );
    }
}
