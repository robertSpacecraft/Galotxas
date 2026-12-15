<?php

namespace App\Services;

use App\Enums\OfficialResultMutationImpact;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use App\Services\CompetitionHistory\ScheduleGenerationPrerequisites;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/** D07: one exclusive E6 root per Championship; see doc39 §§29, 33. */
class GenerateLeagueScheduleService
{
    // One-use receipt, issued only for the SAME exception escaping a clean E6
    // root from the exact Championship lookup. Never a type/ID-only inference.
    private ?ModelNotFoundException $confirmedRootAbsence = null;

    private array $absenceRoots = [];

    public function __construct(
        private readonly OfficialResultMutationGuard $mutationGuard,
        private readonly OfficialResultLockService $locks,
        private readonly MatchScheduleTimePolicy $timePolicy,
        private readonly VenueOccupancyService $occupancy,
        private readonly ChampionshipCalendarWindow $window,
        private readonly LeagueCourtPolicy $courts,
        private readonly LeagueWeekendAllocator $allocator,
        private readonly CompetitionWithdrawalGuard $withdrawals,
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly ScheduleGenerationPrerequisites $prerequisites,
        private readonly CompetitiveHistoryEvidenceReader $history,
        private readonly CompetitiveHistoryProtection $protection,
    ) {}

    public function generate(Championship $championship): void
    {
        $this->confirmedRootAbsence = null;
        $this->absenceRoots = [];
        try {
            $championshipId = (int) $championship->getKey();
            $scope = CompetitionDestructionScope::league($championshipId);
            $this->prerequisites->assertSupported();
        } catch (Throwable $failure) {
            throw CompetitionTransactionFailureException::beforeStart($failure);
        }
        $lookupFailure = null;
        try {
            $this->transaction->run(function (CompetitionTransactionContext $tx) use ($championshipId, $scope, &$lookupFailure): void {
                $this->occupancy->withConflictTranslation(function () use ($tx, $championshipId, $scope, &$lookupFailure): void {
                    $this->replace($tx, $championshipId, $scope, $lookupFailure);
                });
            }, reportPreflightFailure: true);
        } catch (Throwable $failure) {
            // E6 only returns this SAME ordinary exception after confirmed clean
            // rollback. SQL/integrity/finalization failures produce a different
            // wrapper, so neither uncertainty nor cleanup failure earns a receipt.
            if ($lookupFailure !== null && $failure === $lookupFailure) {
                $this->confirmedRootAbsence = $lookupFailure;
                $this->absenceRoots = [Championship::class => $championshipId];
            }
            throw $failure;
        }
    }

    /** Consume provenance at the immediate HTTP boundary, once and by identity. */
    public function consumeConfirmedRootAbsence(Throwable $failure, array $requiredRoots): bool
    {
        $confirmed = $failure === $this->confirmedRootAbsence && $requiredRoots === $this->absenceRoots;
        $this->confirmedRootAbsence = null;
        $this->absenceRoots = [];

        return $confirmed && $failure::class === ModelNotFoundException::class && $failure->getPrevious() === null
            && $failure->getModel() === Championship::class && count($requiredRoots) === 1
            && isset($requiredRoots[Championship::class]) && $failure->getIds() === [$requiredRoots[Championship::class]];
    }

    private function replace(CompetitionTransactionContext $tx, int $championshipId, CompetitionDestructionScope $scope, ?ModelNotFoundException &$lookupFailure): void
    {
        // No reader hint may precede this ancestral prefix.
        try {
            $championship = Championship::query()->lockForUpdate()->findOrFail($championshipId);
        } catch (ModelNotFoundException $missing) {
            if ($missing::class === ModelNotFoundException::class && $missing->getPrevious() === null
                && $missing->getModel() === Championship::class && $missing->getIds() === [$championshipId]
                // A model callback could throw the same native type. Confirm
                // actual absence with a raw current read on this exact root.
                && $tx->connection->table('championships')->where('id', $championshipId)->lockForUpdate()->first(['id']) === null) {
                $lookupFailure = $missing;
            }
            throw $missing;
        }
        // A live Championship re-enumerates its current categories; an empty
        // set is the existing sports message, never a missing root.
        $categories = Category::query()
            ->where('championship_id', $championshipId)
            ->orderBy('id')->lockForUpdate()->get();
        if ($categories->isEmpty()) {
            throw new ScheduleGenerationException('El campeonato no tiene categorías para generar la liga.');
        }
        CategoryArchiveProjection::assertCurrent($tx->connection, $categories);
        $categories = $categories->whereNull('archived_at')->values();
        if ($categories->isEmpty()) {
            throw new ScheduleGenerationException('El campeonato no tiene categorías sin archivar para generar la liga.');
        }
        $ids = $categories->modelKeys();
        $this->mutationGuard->lockAndGuardCategories($ids, OfficialResultMutationImpact::LEAGUE_STRUCTURE);
        if (CategoryOfficialResult::query()->whereIn('category_id', $ids)
            ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new ScheduleGenerationException('No se puede regenerar la liga: existe historial de resultados oficiales.');
        }
        $structure = $this->locks->lockRoundsAndMatches($ids);
        $participants = $this->locks->lockEntriesAndTeams($ids);
        $this->withdrawals->assertMatchesReplaceable($structure['matches']->modelKeys());
        $this->assertReplaceable($structure);
        $pairings = [];
        $maxRounds = 0;
        foreach ($categories as $category) {
            $entries = $participants['entries']->where('category_id', $category->id)
                ->where('status', 'approved')->sortBy('id')->values();
            $this->withdrawals->assertEntriesWritable($entries->modelKeys());
            if ($entries->count() < 2 || $entries->count() > 10) {
                throw new ScheduleGenerationException("La categoría {$category->id} debe tener entre 2 y 10 participantes aprobados para generar la liga.");
            }
            if ($category->age_group === null) {
                throw new ScheduleGenerationException("Clasifica el grupo de edad de la categoría {$category->id} antes de generar la liga.");
            }
            $pairings[$category->id] = $this->buildRoundRobinPairings($entries);
            $maxRounds = max($maxRounds, count($pairings[$category->id]));
        }
        $weekends = $this->window->weekends($championship, $maxRounds)['league'];

        // Existing sports precedence is complete and nothing has been written.
        // Evidence is read once, in this root, after the competition locks.
        $evidence = $this->history->read($tx, $scope);
        $evaluation = $this->protection->evaluate($tx, $evidence, $scope);
        $rounds = $structure['rounds']->where('type', 'league')->values();
        $matches = $structure['matches']->whereIn('round_id', $rounds->modelKeys())->values();

        // One ordered batch includes old origin venues, even legacy/extra
        // courts, and all candidate destinations. No competition lock follows.
        $venues = $this->occupancy->lockAllVenues()
            ->filter(fn ($venue) => in_array($venue->court_number, range(1, 6), true))
            ->sortBy('court_number')->values();
        foreach ($categories as $category) {
            $normal = $this->courts->normalCourts($category, $championship->type);
            if ($this->courts->isFirstMale($category) && $venues->whereIn('court_number', $normal)->isEmpty()) {
                throw new ScheduleGenerationException("Faltan pistas requeridas para la categoría {$category->id}: ".implode(', ', $normal).'. Configura sus números de pista.');
            }
        }

        if ($evaluation->outcome === CompetitiveHistoryOutcome::DENY_PROTECTED) {
            throw ScheduleMutationConflictException::protectedCalendar();
        }
        // Known DEFER states are rejected by assertReplaceable above.
        if ($evaluation->outcome !== CompetitiveHistoryOutcome::ALLOW_CORE) {
            throw new CompetitionScopeIntegrityException('unexpected_schedule_defer');
        }
        // DP-1 (temporary, D07 only): any league genesis in the affected
        // categories blocks, including a first generation. Unreadable is technical.
        $geneses = $evidence->preparatory['geneses'] ?? null;
        if (! is_int($geneses) || $geneses < 0) {
            throw new CompetitionScopeIntegrityException('league_provenance_unreadable');
        }
        if ($geneses > 0) {
            throw ScheduleMutationConflictException::leagueProvenance();
        }

        $tx->assertEvidence($evidence, $scope);
        $this->assertIds($evidence->affected['championships'], [$championshipId]);
        $this->assertIds($evidence->affected['categories'], $ids);
        $this->assertIds($evidence->affected['rounds'], $rounds->modelKeys());
        $this->assertIds($evidence->affected['matches'], $matches->modelKeys());
        $this->assertIds($evidence->affected['entries'], []);
        $this->assertIds($evidence->affected['teams_set_null'], []);
        $this->assertIds($evidence->affected['suggestions_set_null'], []);
        foreach ($ids as $categoryId) {
            if (($evidence->coordinates[$categoryId]['championship_id'] ?? null) !== $championshipId) {
                throw new CompetitionScopeIntegrityException;
            }
        }
        foreach ($rounds as $round) {
            if (! in_array((int) $round->category_id, $ids, true)) {
                throw new CompetitionScopeIntegrityException;
            }
        }
        $this->assertCurrentSet($ids, $rounds->modelKeys(), $matches->modelKeys());

        // Only now: delete the authorized, history-free league set. A planning
        // or persistence failure restores it in full through the same root.
        $this->deleteLeague($tx, $ids, $rounds, $matches);

        $plan = [];
        for ($week = 0; $week < $maxRounds; $week++) {
            $weekMatches = [];
            foreach ($categories as $category) {
                foreach ($pairings[$category->id][$week] ?? [] as $pairing) {
                    $weekMatches[] = $pairing + ['category' => $category];
                }
            }
            $slots = $this->occupancy->availableSlots($this->buildWeekendSlots($weekends[$week], $venues));
            try {
                $plan[$week] = $this->allocator->allocate($weekMatches, $slots, $championship->type);
            } catch (ScheduleGenerationException $exception) {
                throw new ScheduleGenerationException('Jornada '.($week + 1).': '.$exception->getMessage(), previous: $exception);
            }
        }

        $insertedRounds = $insertedMatches = [];
        foreach ($plan as $week => $planned) {
            $persistedRounds = [];
            foreach ($planned as $match) {
                $categoryId = $match['category']->id;
                $round = $persistedRounds[$categoryId] ??= $this->insertRound($tx, [
                    'category_id' => $categoryId,
                    'name' => 'Jornada '.($week + 1),
                    'order' => $week + 1,
                    'type' => 'league',
                    'phase' => 'league',
                    'stage' => 'matchday',
                ], $insertedRounds);
                $slot = $match['slot'];
                $this->timePolicy->assertCanonicalStart($slot['scheduled_at']);
                $insertedMatches[] = $this->insertMatch($tx, [
                    'round_id' => $round->id,
                    'venue_id' => $slot['venue_id'],
                    'home_entry_id' => $match['home']->id,
                    'away_entry_id' => $match['away']->id,
                    'scheduled_date' => $slot['scheduled_at'],
                    'status' => 'scheduled',
                ])->id;
            }
        }
        $this->assertCurrentSet($ids, $insertedRounds, $insertedMatches);
    }

    private function assertReplaceable(array $structure): void
    {
        if ($structure['rounds']->contains(fn ($round) => $round->type !== 'league'
            || ! in_array($round->phase, [null, 'league'], true)
            || ! in_array($round->stage, [null, 'matchday'], true))) {
            throw new ScheduleGenerationException('No se puede regenerar la liga: existe Copa u otra estructura dependiente. Revisa el campeonato.');
        }
        foreach ($structure['matches'] as $match) {
            if ($match->status->value !== 'scheduled'
                || $match->home_score !== null || $match->away_score !== null
                || $match->winner_entry_id !== null || $match->submitted_by !== null || $match->validated_by !== null) {
                throw new ScheduleGenerationException('No se puede regenerar la liga: hay resultados o cambios de estado con historia que debe conservarse.');
            }
        }
        $matchIds = $structure['matches']->modelKeys();
        foreach (['match_result_reports', 'match_reschedule_requests'] as $table) {
            if (DB::table($table)->whereIn('game_match_id', $matchIds)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
                throw new ScheduleGenerationException('No se puede regenerar la liga: hay informes de resultado o solicitudes de reprogramación.');
            }
        }
    }

    private function assertIds(array $actual, array $expected): void
    {
        $actual = array_map('intval', $actual);
        $expected = array_map('intval', $expected);
        if (count(array_unique($actual)) !== count($actual) || count(array_unique($expected)) !== count($expected)) {
            throw new CompetitionScopeIntegrityException;
        }
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new CompetitionScopeIntegrityException;
        }
    }

    /** The live league set of the locked categories must equal the authorized one. */
    private function assertCurrentSet(array $categoryIds, array $roundIds, array $matchIds): void
    {
        $actualRounds = Round::query()->whereIn('category_id', $categoryIds)->where('type', 'league')
            ->orderBy('id')->pluck('id')->all();
        $this->assertIds($actualRounds, $roundIds);
        $this->assertIds(GameMatch::query()->whereIn('round_id', $actualRounds)->orderBy('id')->pluck('id')->all(), $matchIds);
    }

    /** Builder deletes intentionally require the audited, extension-free model graph. */
    private function deleteLeague(CompetitionTransactionContext $tx, array $categoryIds, Collection $rounds, Collection $matches): void
    {
        $tx->assertActive();
        $deletedMatches = $deletedRounds = 0;
        foreach ($categoryIds as $categoryId) {
            $categoryRounds = $rounds->where('category_id', $categoryId)->modelKeys();
            if ($categoryRounds === []) {
                continue;
            }
            $categoryMatches = $matches->whereIn('round_id', $categoryRounds)->modelKeys();
            $affected = GameMatch::query()->whereIn('round_id', $categoryRounds)->whereKey($categoryMatches)->delete();
            $this->prerequisites->assertAffectedRows($affected, $categoryMatches);
            $deletedMatches += $affected;
            if (GameMatch::query()->whereIn('round_id', $categoryRounds)->exists()) {
                throw new CompetitionScopeIntegrityException;
            }
            $affected = Round::query()->whereKey($categoryRounds)->where('category_id', $categoryId)
                ->where('type', 'league')->delete();
            $this->prerequisites->assertAffectedRows($affected, $categoryRounds);
            $deletedRounds += $affected;
        }
        $this->prerequisites->assertAffectedRows($deletedMatches, $matches->modelKeys());
        $this->prerequisites->assertAffectedRows($deletedRounds, $rounds->modelKeys());
        if (Round::query()->whereKey($rounds->modelKeys())->exists()
            || GameMatch::query()->whereKey($matches->modelKeys())->exists()
            || GameMatch::query()->whereIn('round_id', $rounds->modelKeys())->exists()) {
            throw new CompetitionScopeIntegrityException;
        }
    }

    private function insertRound(CompetitionTransactionContext $tx, array $attributes, array &$inserted): Round
    {
        $round = Round::create($attributes);
        $this->assertPersisted($tx, $round, $attributes);
        $inserted[] = $round->id;

        return $round;
    }

    private function insertMatch(CompetitionTransactionContext $tx, array $attributes): GameMatch
    {
        $attributes += ['home_score' => null, 'away_score' => null, 'winner_entry_id' => null, 'submitted_by' => null, 'validated_by' => null];
        $match = GameMatch::create($attributes);
        $this->assertPersisted($tx, $match, $attributes);

        return $match;
    }

    private function assertPersisted(CompetitionTransactionContext $tx, Round|GameMatch $model, array $attributes): void
    {
        $this->prerequisites->assertInserted($tx, $model);
        $row = $tx->connection->table($model->getTable())->where('id', $model->getKey())->first();
        if ($row === null) {
            throw new CompetitionScopeIntegrityException('inserted_schedule_missing');
        }
        foreach ($attributes as $field => $expected) {
            if ($field === 'scheduled_date') {
                $expected = $model->fromDateTime($expected);
            }
            $actual = $row->$field;
            if (($actual === null) !== ($expected === null) || (string) $actual !== (string) $expected) {
                throw new CompetitionScopeIntegrityException('inserted_schedule_attributes');
            }
        }
    }

    private function buildWeekendSlots(Carbon $friday, Collection $venues): array
    {
        $slots = [];
        foreach ([0, 1] as $day) {
            foreach ([17, 18, 19, 20] as $hour) {
                foreach ($venues as $venue) {
                    $slots[] = [
                        'venue_id' => $venue->id,
                        'court_number' => $venue->court_number,
                        'scheduled_at' => $friday->copy()->addDays($day)->setTime($hour, 0, 0),
                    ];
                }
            }
        }

        return $slots;
    }

    /**
     * Algoritmo round robin a una vuelta.
     *
     * Devuelve array de rondas, cada ronda con emparejamientos:
     * [
     *   [
     *     ['home' => CategoryEntry, 'away' => CategoryEntry],
     *   ],
     * ]
     */
    private function buildRoundRobinPairings(Collection $entries): array
    {
        $participants = $entries->values()->all();

        if (count($participants) % 2 !== 0) {
            $participants[] = null; // bye
        }

        $numParticipants = count($participants);
        $numRounds = $numParticipants - 1;
        $matchesPerRound = $numParticipants / 2;

        $rounds = [];

        for ($round = 0; $round < $numRounds; $round++) {
            $pairings = [];

            for ($i = 0; $i < $matchesPerRound; $i++) {
                $home = $participants[$i];
                $away = $participants[$numParticipants - 1 - $i];

                if ($home !== null && $away !== null) {
                    // Alternancia simple para evitar sesgo fijo home/away
                    if ($round % 2 === 0) {
                        $pairings[] = ['home' => $home, 'away' => $away];
                    } else {
                        $pairings[] = ['home' => $away, 'away' => $home];
                    }
                }
            }

            $rounds[] = $pairings;

            // Rotación manteniendo fijo el primero
            $fixed = array_shift($participants);
            $last = array_pop($participants);
            array_unshift($participants, $last);
            array_unshift($participants, $fixed);
        }

        return $rounds;
    }
}
