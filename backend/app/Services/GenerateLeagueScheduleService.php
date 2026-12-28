<?php

namespace App\Services;

use App\Enums\ChampionshipType;
use App\Enums\OfficialResultMutationImpact;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use App\Services\CompetitionHistory\ScheduleGenerationPrerequisites;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\LeagueCompetition\LeagueSnapshotProjection;
use App\Services\LeagueCompetition\LeagueWithdrawalObservation;
use App\Services\Notifications\CompetitionNotifier;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/** D07: one exclusive E6 root per Championship; see doc39 §§29, 33. */
class GenerateLeagueScheduleService
{
    public const PROTECTED_RESULTS = 'No se puede regenerar la liga: hay resultados o cambios de estado con historia que debe conservarse.';

    public const COMPOSITION_CLOSED = 'La composición está cerrada: la Liga del campeonato ya tiene resultados o cambios de estado que deben conservarse. No se admiten altas ni bajas de inscripción. Para una baja, usa la retirada competitiva.';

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
        private readonly LeagueProvenance $provenance,
        private readonly LeagueWithdrawalObservation $observations,
        private readonly CategoryEntryService $entries,
        private readonly MatchParticipantTransaction $participantTransaction,
        private readonly CompetitionNotifier $notifier,
    ) {}

    public function generate(Championship $championship, ?User $actor = null): void
    {
        $this->runGeneration($championship->id, $actor);
    }

    /**
     * A composition change with League fixtures consumes the same E6 root and
     * replacement implementation as D07. An ambient caller can only perform a
     * participant edit that does not require replacing any calendar.
     */
    public function changeComposition(Category $category, callable $change, ?User $actor = null, bool $registration = false, array $newPlayerIds = []): mixed
    {
        $ambient = DB::transactionLevel() > 0;
        // The unlocked hint only chooses a route. The category mutex always
        // decides whether its ordinary writer can run without replacement.
        if ($ambient || ($registration && $category->championship()->value('type') === ChampionshipType::DOUBLES)
            || ! $category->rounds()->where('type', 'league')->exists()) {
            $requiresRoot = new CategoryEntryIntegrityException('Cambiar la composición de una liga requiere regenerar el campeonato en una transacción propia.');
            try {
                return $this->participantTransaction->run(function () use ($category, $change, $registration, $requiresRoot) {
                    $lock = $this->entries->lockForParticipantMutation($category);
                    $this->entries->assertBeforeFirstValidation($lock->category->id);
                    if ((! $registration || $this->entries->modality($lock) === ChampionshipType::SINGLES)
                        && $lock->category->rounds()->where('type', 'league')->exists()) {
                        throw $requiresRoot;
                    }

                    return $change($lock);
                });
            } catch (CategoryEntryIntegrityException $error) {
                if ($ambient || $error !== $requiresRoot) {
                    throw $error;
                }
                // The first unit rolled back without writes. Start once from
                // the Championship prefix and recheck all guards under it.
            }
        }

        try {
            return $this->runGeneration($category->championship_id, $actor, $category->id, $change, $registration, $newPlayerIds);
        } catch (ScheduleGenerationException|ScheduleMutationConflictException|InvalidArgumentException $failure) {
            // Same rejection, worded for the operation the administrator requested.
            if (in_array($failure->getMessage(), [self::PROTECTED_RESULTS, CompetitionWithdrawalGuard::PROTECTED_MATCH], true)) {
                throw new CategoryEntryIntegrityException(self::COMPOSITION_CLOSED);
            }
            if ($failure instanceof InvalidArgumentException) {
                throw $failure;
            }
            throw new CategoryEntryIntegrityException($failure->getMessage());
        }
    }

    private function runGeneration(int $championshipId, ?User $actor, ?int $target = null, ?callable $change = null, bool $registration = false, array $newPlayerIds = []): mixed
    {
        $this->confirmedRootAbsence = null;
        $this->absenceRoots = [];
        try {
            $scope = CompetitionDestructionScope::league($championshipId);
            $this->prerequisites->assertSupported();
        } catch (Throwable $failure) {
            throw CompetitionTransactionFailureException::beforeStart($failure);
        }
        $lookupFailure = null;
        // Category => entries this generation gives their first calendar. Stays empty unless a calendar is generated.
        $calendars = [];
        try {
            $result = $this->transaction->run(function (CompetitionTransactionContext $tx) use ($championshipId, $scope, &$lookupFailure, $actor, $target, $change, $registration, $newPlayerIds, &$calendars) {
                return $this->occupancy->withConflictTranslation(
                    function () use ($tx, $championshipId, $scope, &$lookupFailure, $actor, $target, $change, $registration, $newPlayerIds, &$calendars) {
                        return $this->replace($tx, $championshipId, $scope, $lookupFailure, $actor, $target, $change, $registration, $newPlayerIds, $calendars);
                    }
                );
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
        $this->notifier->leagueCalendarsAvailable($calendars, $actor);

        return $result;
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

    private function replace(CompetitionTransactionContext $tx, int $championshipId, CompetitionDestructionScope $scope, ?ModelNotFoundException &$lookupFailure, ?User $actor, ?int $target, ?callable $change, bool $registration, array $newPlayerIds, array &$calendars): mixed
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
        if ($categories->isEmpty() && $target === null) {
            throw new ScheduleGenerationException('El campeonato no tiene categorías para generar la liga.');
        }
        CategoryArchiveProjection::assertCurrent($tx->connection, $categories);
        if ($target !== null) {
            $selected = $categories->find($target) ?? throw (new ModelNotFoundException)->setModel(Category::class, [$target]);
            CategoryArchivedException::assertActive($selected);
            if (($registration && $championship->type === ChampionshipType::DOUBLES)
                || ! $selected->rounds()->where('type', 'league')->exists()) {
                $lock = $this->entries->lockForParticipantMutation($selected);
                $this->entries->assertBeforeFirstValidation($target);

                return $change($lock);
            }
        }
        $categories = $categories->whereNull('archived_at')->values();
        if ($categories->isEmpty()) {
            throw new ScheduleGenerationException('El campeonato no tiene categorías sin archivar para generar la liga.');
        }
        $ids = $categories->modelKeys();
        $officialLocks = $this->locks->lockCategoriesAndCurrentOfficialResults($ids);
        foreach ($officialLocks as $locked) {
            if ($locked->category->id === $target) {
                $this->mutationGuard->assertAllowed($locked, OfficialResultMutationImpact::PARTICIPANTS);
            }
            $this->mutationGuard->assertAllowed($locked, OfficialResultMutationImpact::LEAGUE_STRUCTURE);
        }
        if (CategoryOfficialResult::query()->whereIn('category_id', $ids)
            ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new ScheduleGenerationException('No se puede regenerar la liga: existe historial de resultados oficiales.');
        }
        $structure = $this->locks->lockRoundsAndMatches($ids);
        $participants = $this->locks->lockEntriesAndTeams($ids);
        $this->withdrawals->assertMatchesReplaceable($structure['matches']->modelKeys());
        $this->assertReplaceable($structure);
        if ($target === null) {
            [$pairings, $maxRounds, $weekends] = $this->planInputs($championship, $categories, $participants['entries']);
        } else {
            $this->entries->assertBeforeFirstValidation($target);
        }

        // Existing sports precedence is complete and nothing has been written.
        // Evidence is read once, in this root, after the competition locks.
        $evidence = $this->history->read($tx, $scope);
        $evaluation = $this->protection->evaluate($tx, $evidence, $scope);
        $rounds = $structure['rounds']->where('type', 'league')->values();
        $matches = $structure['matches']->whereIn('round_id', $rounds->modelKeys())->values();

        if ($target === null) {
            $venues = $this->planVenues($championship, $categories);
        }
        if ($evaluation->outcome === CompetitiveHistoryOutcome::DENY_PROTECTED) {
            throw ScheduleMutationConflictException::protectedCalendar();
        }
        // Known DEFER states are rejected by assertReplaceable above.
        if ($evaluation->outcome !== CompetitiveHistoryOutcome::ALLOW_CORE) {
            throw new CompetitionScopeIntegrityException('unexpected_schedule_defer');
        }
        $provenance = [];
        foreach ($categories as $category) {
            $categoryId = $category->id;
            $roundIds = $rounds->where('category_id', $categoryId)->pluck('id')->sort()->values()->all();
            try {
                $record = $this->provenance->read($categoryId);
                $current = $record['manifests'][array_key_last($record['manifests'])] ?? null;
                $withdrawals = LeagueSnapshotProjection::rows(DB::table('category_entry_withdrawals')->whereIntegerInRaw('category_entry_id',
                    $participants['entries']->where('category_id', $categoryId)->pluck('id')->all()), LeagueSnapshotProjection::shape('withdrawals'), false);
                $observedIds = DB::table('category_entry_withdrawal_observations')->where('category_id', $categoryId)
                    ->orderBy('id')->pluck('withdrawal_id')->all();
                if (array_diff($observedIds, array_column($withdrawals, 'id')) !== []) {
                    throw new CompetitionScopeIntegrityException('foreign_withdrawal_observation');
                }
                foreach ($withdrawals as $withdrawal) {
                    $causes = LeagueSnapshotProjection::rows(DB::table('category_entry_withdrawal_matches')->where('withdrawal_id', $withdrawal['id']),
                        LeagueSnapshotProjection::shape('withdrawalMatches'), false);
                    $observation = $this->observations->read($categoryId, $withdrawal, $this->observations->causes($causes), $record, false);
                    if ($observation !== null && $observation['generation_context'] === 'manifested_generation') {
                        throw ScheduleMutationConflictException::protectedCalendar();
                    }
                }
                foreach ($record['manifests'] as $manifest) {
                    $this->provenance->assertRun($manifest);
                }
                if ($current !== null) {
                    $this->provenance->assertCurrentStructure($categoryId, $current, $championship->type->value, $roundIds);
                }
                $genesis = $record['genesis'];
                if (($genesis !== null && $genesis['data']['championship_id'] !== $championshipId)
                    || ($current === null && $genesis !== null && $genesis['boundary_kind'] === 'empty_instrumented' && $roundIds !== [])) {
                    throw new CompetitionScopeIntegrityException('generation_boundary');
                }
            } catch (CompetitionScopeIntegrityException) {
                throw ScheduleMutationConflictException::leagueProvenance();
            }

            $provenance[$categoryId] = [$genesis, $current, $roundIds];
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
        foreach ($provenance as $categoryId => [$genesis, $current, $roundIds]) {
            if ($genesis === null) {
                $genesis = $this->provenance->establish($categoryId, $championshipId, $championship->type->value, 'legacy_boundary', $actor, [
                    'scope' => 'league_generation', 'round_ids' => $roundIds,
                    'fixture_ids' => $matches->whereIn('round_id', $roundIds)->pluck('id')->sort()->values()->all(),
                ]);
                $genesis['data'] = $this->provenance->decode($genesis, 'genesis');
            }
            $provenance[$categoryId] = [$genesis, $current];
        }

        // Only now: delete the authorized, history-free league set. A planning
        // or persistence failure restores it in full through the same root.
        if ($target !== null) {
            DB::table('players')->whereIntegerInRaw('id', $newPlayerIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $lockedVenues = $this->occupancy->lockAllVenues();
        }
        $this->deleteLeague($tx, $ids, $rounds, $matches);

        $result = null;
        if ($target !== null) {
            $lock = $this->entries->lockForParticipantMutation($selected);
            $result = $change($lock);
            if (is_string($result)) {
                throw new CategoryEntryIntegrityException($result);
            }
            $participants = $this->locks->lockEntriesAndTeams($ids);
            [$pairings, $maxRounds, $weekends] = $this->planInputs($championship, $categories, $participants['entries']);
            $venues = $this->planVenues($championship, $categories, $lockedVenues);
        }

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

        $insertedRounds = $insertedMatches = $drawn = [];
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
                $drawn[$categoryId][] = $match['home']->id;
                $drawn[$categoryId][] = $match['away']->id;
            }
        }
        $this->assertCurrentSet($ids, $insertedRounds, $insertedMatches);

        $run = (string) Str::uuid();
        foreach ($ids as $id) {
            [$genesis, $previous] = $provenance[$id];
            $newRounds = DB::table('rounds')->where('category_id', $id)->whereIntegerInRaw('id', $insertedRounds)
                ->orderBy('id')->pluck('id')->all();
            $newEntries = $participants['entries']->where('category_id', $id)->where('status', 'approved')->pluck('id')->sort()->values()->all();
            $structure = $this->provenance->structure($id, $championship->type->value, $newEntries, $newRounds);
            $this->provenance->append($genesis, $previous, $run, $ids, $structure, $actor);
        }
        foreach ($ids as $id) {
            $chain = $this->provenance->read($id)['manifests'];
            $current = $chain[array_key_last($chain)];
            if ($current['generation_run_id'] !== $run) {
                throw new CompetitionScopeIntegrityException('generation_run_not_persisted');
            }
            $this->provenance->assertRun($current);
        }
        foreach ($ids as $id) {
            $replaced = $matches->whereIn('round_id', $rounds->where('category_id', $id)->modelKeys());
            $calendars[$id] = collect($drawn[$id] ?? [])->unique()
                ->diff($replaced->pluck('home_entry_id')->merge($replaced->pluck('away_entry_id')))->values()->all();
        }

        return $result;
    }

    private function planInputs(Championship $championship, Collection $categories, Collection $participants): array
    {
        $pairings = [];
        $maxRounds = 0;
        foreach ($categories as $category) {
            $entries = $participants->where('category_id', $category->id)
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

        return [$pairings, $maxRounds, $weekends];
    }

    private function planVenues(Championship $championship, Collection $categories, ?Collection $locked = null): Collection
    {
        // One ordered batch includes old origin venues, even legacy/extra
        // courts, and all candidate destinations. No competition lock follows.
        $venues = ($locked ?? $this->occupancy->lockAllVenues())
            ->filter(fn ($venue) => in_array($venue->court_number, range(1, 6), true))
            ->sortBy('court_number')->values();
        foreach ($categories as $category) {
            $normal = $this->courts->normalCourts($category, $championship->type);
            if ($this->courts->isFirstMale($category) && $venues->whereIn('court_number', $normal)->isEmpty()) {
                throw new ScheduleGenerationException("Faltan pistas requeridas para la categoría {$category->id}: ".implode(', ', $normal).'. Configura sus números de pista.');
            }
        }

        return $venues;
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
                throw new ScheduleGenerationException(self::PROTECTED_RESULTS);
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
