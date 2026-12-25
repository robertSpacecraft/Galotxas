<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
use App\Enums\MatchRescheduleRequestStatus;
use App\Enums\MatchResultReportSide;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\MatchRescheduleRequest;
use App\Models\Player;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class MatchRescheduleRequestService
{
    public const CLOSED_MESSAGE = 'La organización cerró la solicitud de reprogramación de este partido. Los cambios de horario se gestionan por la vía administrativa.';

    public function __construct(
        private readonly CompetitionWithdrawalGuard $mutationGuard,
        private readonly MatchScheduleTimePolicy $timePolicy,
        private readonly VenueOccupancyService $occupancy,
        private readonly MatchParticipantTransaction $transaction,
    ) {}

    public function submitRequest(
        GameMatch $match,
        User $user,
        string $scheduledDate,
        string $scheduledTime,
        int $venueId,
        ?string $comment = null
    ): MatchRescheduleRequest {
        $player = $user->player;

        if (! $player) {
            throw new InvalidArgumentException('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        $requestedDateTime = $this->timePolicy->fromHumanInput($scheduledDate, $scheduledTime);
        $this->timePolicy->assertCanonicalStart($requestedDateTime);

        return $this->transaction->run(function () use ($match, $user, $player, $requestedDateTime, $venueId, $comment) {
            $lockedMatch = $this->mutationGuard->lockAndGuardMatch($match, guardOfficialResults: false);

            $lockedMatch->load([
                'homeEntry.player',
                'homeEntry.team.players',
                'awayEntry.player',
                'awayEntry.team.players',
                'round.category.championship',
            ]);

            $this->assertMatchAllowsRescheduleRequests($lockedMatch);

            $side = $this->resolvePlayerSide($lockedMatch, $player);

            /** @var MatchRescheduleRequest|null $sameSideRequest */
            $sameSideRequest = MatchRescheduleRequest::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $side->value)
                ->lockForUpdate()->first();

            if ($sameSideRequest && (int) $sameSideRequest->player_id !== (int) $player->id) {
                throw new InvalidArgumentException('Tu lado ya ha enviado una solicitud de reprogramación para este partido.');
            }

            $oppositeSide = $side === MatchResultReportSide::HOME
                ? MatchResultReportSide::AWAY
                : MatchResultReportSide::HOME;

            /** @var MatchRescheduleRequest|null $oppositeRequest */
            $oppositeRequest = MatchRescheduleRequest::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $oppositeSide->value)
                ->lockForUpdate()->first();

            $this->assertNoClosedRequest([$sameSideRequest, $oppositeRequest]);

            if ($oppositeRequest !== null) {
                throw new InvalidArgumentException('Ya existe una solicitud rival pendiente. Debes confirmarla, no crear una nueva.');
            }

            $this->occupancy->assertSoftAvailable($lockedMatch, $requestedDateTime, $venueId);

            try {
                $values = [
                    'user_id' => $user->id,
                    'player_id' => $player->id,
                    'requested_scheduled_date' => $requestedDateTime,
                    'requested_venue_id' => $venueId,
                    'status' => MatchRescheduleRequestStatus::SUBMITTED->value,
                    'comment' => $comment,
                ];
                // Reuse the current locked row instead of updateOrCreate's
                // consistent read, which may see an old caller snapshot.
                if ($sameSideRequest !== null) {
                    $sameSideRequest->update($values);
                    $request = $sameSideRequest;
                } else {
                    $request = MatchRescheduleRequest::query()->create($values + [
                        'game_match_id' => $lockedMatch->id,
                        'side' => $side->value,
                    ]);
                }
            } catch (QueryException $exception) {
                if (($exception->errorInfo[1] ?? null) !== 1062
                    || ! str_contains($exception->getMessage(), 'match_reschedule_requests_match_side_unique')) {
                    throw $exception;
                }
                throw new InvalidArgumentException('Se ha producido un conflicto al guardar la solicitud. Inténtalo de nuevo.');
            }

            return $request->fresh('requestedVenue');
        });
    }

    public function confirmRequest(
        GameMatch $match,
        User $user
    ): MatchRescheduleRequest {
        $player = $user->player;

        if (! $player) {
            throw new InvalidArgumentException('El usuario autenticado no tiene un perfil de jugador asociado.');
        }

        return $this->transaction->run(function () use ($match, $user, $player) {
            $lockedMatch = $this->mutationGuard->lockAndGuardMatch($match);

            $lockedMatch->load([
                'homeEntry.player',
                'homeEntry.team.players',
                'awayEntry.player',
                'awayEntry.team.players',
                'round.category.championship',
            ]);

            $this->assertMatchAllowsRescheduleRequests($lockedMatch);

            $side = $this->resolvePlayerSide($lockedMatch, $player);

            /** @var MatchRescheduleRequest|null $mySideRequest */
            $mySideRequest = MatchRescheduleRequest::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $side->value)
                ->lockForUpdate()->first();

            if ($mySideRequest !== null) {
                throw new InvalidArgumentException('Tu lado ya ha enviado una solicitud de reprogramación para este partido.');
            }

            $oppositeSide = $side === MatchResultReportSide::HOME
                ? MatchResultReportSide::AWAY
                : MatchResultReportSide::HOME;

            /** @var MatchRescheduleRequest|null $oppositeRequest */
            $oppositeRequest = MatchRescheduleRequest::query()
                ->where('game_match_id', $lockedMatch->id)
                ->where('side', $oppositeSide->value)
                ->lockForUpdate()->first();

            if ($oppositeRequest === null) {
                throw new InvalidArgumentException('No existe ninguna solicitud rival para confirmar.');
            }

            $this->assertNoClosedRequest([$oppositeRequest]);

            $requestedDateTime = $oppositeRequest->requested_scheduled_date;
            $requestedVenueId = (int) $oppositeRequest->requested_venue_id;

            $this->timePolicy->assertCanonicalStart($requestedDateTime);
            $this->occupancy->assertTargetCanBePersisted(
                $lockedMatch,
                $requestedDateTime,
                $requestedVenueId,
                $lockedMatch->status,
            );

            /** @var MatchRescheduleRequest $confirmation */
            $confirmation = $this->occupancy->withConflictTranslation(function () use (
                $lockedMatch,
                $oppositeRequest,
                $player,
                $requestedDateTime,
                $requestedVenueId,
                $side,
                $user,
            ): MatchRescheduleRequest {
                $confirmation = MatchRescheduleRequest::query()->create([
                    'game_match_id' => $lockedMatch->id,
                    'user_id' => $user->id,
                    'player_id' => $player->id,
                    'side' => $side->value,
                    'requested_scheduled_date' => $requestedDateTime,
                    'requested_venue_id' => $requestedVenueId,
                    'status' => MatchRescheduleRequestStatus::VALIDATED->value,
                    'comment' => null,
                ]);

                $oppositeRequest->update([
                    'status' => MatchRescheduleRequestStatus::VALIDATED->value,
                ]);

                $lockedMatch->update([
                    'scheduled_date' => $requestedDateTime,
                    'venue_id' => $requestedVenueId,
                ]);

                return $confirmation;
            });

            return $confirmation->fresh('requestedVenue');
        });
    }

    /**
     * G0.4: an administratively closed request is immutable evidence. It is
     * never confirmed, overwritten or reused, and its side cannot open another
     * row (one per side); schedule changes then use the administrative route.
     *
     * @param  list<MatchRescheduleRequest|null>  $requests
     */
    private function assertNoClosedRequest(array $requests): void
    {
        $ids = collect($requests)->filter()->map(fn (MatchRescheduleRequest $request): int => (int) $request->id)->sort()->values()->all();
        if ($ids !== [] && DB::table('league_incident_resolutions')->whereIn('reschedule_request_id', $ids)
            ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new InvalidArgumentException(self::CLOSED_MESSAGE);
        }
    }

    protected function assertMatchAllowsRescheduleRequests(GameMatch $match): void
    {
        if (
            $match->status === GameMatchStatus::VALIDATED
            || $match->status === GameMatchStatus::CANCELLED
            || $match->status === GameMatchStatus::POSTPONED
            || $match->status === GameMatchStatus::UNDER_REVIEW
        ) {
            throw new InvalidArgumentException('Este partido no admite solicitudes de reprogramación.');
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
