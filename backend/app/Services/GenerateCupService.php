<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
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
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use App\Services\CompetitionHistory\ScheduleGenerationPrerequisites;
use App\Services\CupCompetition\CupDrawReader;
use App\Services\CupCompetition\CupDrawSourceV1;
use App\Services\CupCompetition\CupOfficialSchemaResolver;
use App\Services\CupCompetition\CupQualification;
use App\Services\CupCompetition\CupQualificationReader;
use App\Services\CupCompetition\CupWithdrawalEvidenceReader;
use App\Services\CupCompetition\CupWithdrawalEvidenceWriter;
use App\Services\Notifications\CompetitionNotifier;
use App\Services\Ranking\BuildCategoryRankingService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Throwable;

class GenerateCupService
{
    // One-use receipt, issued only for the SAME exception escaping a clean E6
    // root from an exact required-root lookup. Never a type/ID-only inference.
    private ?ModelNotFoundException $confirmedRootAbsence = null;

    private array $absenceRoots = [];

    public function __construct(
        private readonly BuildCategoryRankingService $rankingService,
        private readonly OfficialResultMutationGuard $mutationGuard,
        private readonly OfficialResultLockService $locks,
        private readonly ChampionshipCalendarWindow $window,
        private readonly CupSchedulePolicy $schedule,
        private readonly VenueOccupancyService $occupancy,
        private readonly MatchScheduleTimePolicy $timePolicy,
        private readonly CompetitionWithdrawalGuard $withdrawals,
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly ScheduleGenerationPrerequisites $prerequisites,
        private readonly CompetitiveHistoryEvidenceReader $history,
        private readonly CompetitiveHistoryProtection $protection,
        private readonly CupQualificationReader $qualification,
        private readonly OfficialResultActorSnapshotService $actors,
        private readonly CupDrawReader $draws,
        private readonly CupWithdrawalEvidenceReader $cupEvidence,
        private readonly CupWithdrawalEvidenceWriter $cupResolutions,
        private readonly CupOfficialSchemaResolver $cupSchemas,
        private readonly CompetitionNotifier $notifier,
    ) {}

    /** Constitutes a draw from the current verified League v2 result. */
    public function generateSemifinalsFromOfficialLeague(Category $category, User $actor): void
    {
        $this->mutate($category, 'semifinals', function (Category $category, Championship $championship, array $structure) use ($actor): Closure {
            $this->locks->lockEntriesAndTeams([$category->id]);
            $qualification = $this->qualification->read((int) $category->id);
            if (! $qualification->usable()) {
                throw new ScheduleGenerationException(match ($qualification->issues[0] ?? null) {
                    'league_not_official' => 'La Copa se genera desde la clasificación oficial de Liga: oficializa antes la Liga.',
                    'league_source_not_v2' => 'La Liga oficial vigente no dispone de evidencia v2 verificable para generar la Copa.',
                    default => 'La evidencia oficial de Liga no es coherente con la categoría; no se puede generar la Copa.',
                });
            }
            $selection = $qualification->selection();
            if ($selection === null) {
                throw new ScheduleGenerationException('No hay suficientes participantes disponibles para generar la copa. Se necesitan al menos 4.');
            }
            // Prior draws are verified and kept; the new draw always takes the next sequence.
            $sequence = $this->draws->read((int) $category->id)['next_sequence'];

            $this->schedule->finalHour($category);
            $friday = $this->window->weekends($championship, 0)['cup'][0];
            $this->assertReplaceable($structure['rounds']->where('type', 'cup'), $structure['matches']);

            return function (CompetitionTransactionContext $tx, Collection $rounds, Collection $matches, Collection $venues) use ($category, $selection, $friday, $qualification, $actor, $sequence): array {
                $this->deleteCupRounds($tx, $category, $rounds, $matches);
                $slots = $this->availableSlots($this->schedule->slots($friday, [17, 18, 19, 20], $venues), 2, 'semifinales');
                $seeds = array_column($selection, 'entry_id', 'seed');
                $semiRound = $this->insertRound($tx, [
                    'category_id' => $category->id, 'name' => 'Semifinales', 'order' => 100,
                    'type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal',
                ]);
                $fixtures = [];
                foreach (CupDrawSourceV1::PAIRINGS as $index => [$home, $away]) {
                    $match = $this->insertMatch($tx, [
                        'round_id' => $semiRound->id, 'venue_id' => $slots[$index]['venue_id'],
                        'home_entry_id' => $seeds[$home], 'away_entry_id' => $seeds[$away],
                        'scheduled_date' => $slots[$index]['scheduled_at'], 'status' => 'scheduled',
                    ]);
                    $fixtures[] = ['id' => (int) $match->id, 'order' => $index + 1, 'home_entry_id' => $seeds[$home], 'away_entry_id' => $seeds[$away]];
                }
                $drawId = $this->insertDrawSource($tx, $category, $qualification, $semiRound, $fixtures, $actor, $sequence);

                return ['rounds' => [$semiRound->id], 'matches' => array_column($fixtures, 'id'), 'draw' => $drawId,
                    'entries' => ['semifinal' => array_values($seeds)]];
            };
        }, $actor);
    }

    public function generateSemifinals(Category $category): void
    {
        $this->mutate($category, 'semifinals', function (Category $category, Championship $championship, array $structure): Closure {
            $this->locks->lockEntriesAndTeams([$category->id]);
            $this->withdrawals->assertCupGenerationAllowed($category->id);
            if (DB::table('cup_renunciations')->where('category_id', $category->id)->exists()) {
                throw new ScheduleGenerationException('Hay renuncias de Copa registradas. El generador anterior no puede aplicarlas.');
            }
            if ($this->draws->read($category->id)['current'] !== null) {
                throw new ScheduleGenerationException('El cuadro acreditado requiere el recorrido de Copa v2.');
            }

            $ranking = $this->rankingService->build($category);

            if ($ranking->count() < 4) {
                throw new ScheduleGenerationException('No hay suficientes participantes para generar la copa. Se necesitan al menos 4.');
            }

            $top4 = $ranking->take(4)->values();

            $this->schedule->finalHour($category);
            $friday = $this->window->weekends($championship, 0)['cup'][0];
            $this->assertReplaceable($structure['rounds']->where('type', 'cup'), $structure['matches']);

            return function (CompetitionTransactionContext $tx, Collection $rounds, Collection $matches, Collection $venues) use ($category, $top4, $friday): array {
                $this->deleteCupRounds($tx, $category, $rounds, $matches);
                $slots = $this->availableSlots($this->schedule->slots($friday, [17, 18, 19, 20], $venues), 2, 'semifinales');

                $semiRound = $this->insertRound($tx, [
                    'category_id' => $category->id,
                    'name' => 'Semifinales',
                    'order' => 100,
                    'type' => 'cup',
                    'phase' => 'cup',
                    'stage' => 'semifinal',
                ]);

                // 1º vs 4º
                $first = $this->insertMatch($tx, [
                    'round_id' => $semiRound->id,
                    'venue_id' => $slots[0]['venue_id'],
                    'home_entry_id' => $top4[0]['entry_id'],
                    'away_entry_id' => $top4[3]['entry_id'],
                    'scheduled_date' => $slots[0]['scheduled_at'],
                    'status' => 'scheduled',
                ]);

                // 2º vs 3º
                $second = $this->insertMatch($tx, [
                    'round_id' => $semiRound->id,
                    'venue_id' => $slots[1]['venue_id'],
                    'home_entry_id' => $top4[1]['entry_id'],
                    'away_entry_id' => $top4[2]['entry_id'],
                    'scheduled_date' => $slots[1]['scheduled_at'],
                    'status' => 'scheduled',
                ]);

                return ['rounds' => [$semiRound->id], 'matches' => [$first->id, $second->id],
                    'entries' => ['semifinal' => $top4->pluck('entry_id')->all()]];
            };
        });
    }

    public function deleteCup(Category $category): void
    {
        $this->mutate($category, 'delete', function (Category $category, Championship $championship, array $structure): Closure {
            $this->assertReplaceable($structure['rounds']->where('type', 'cup'), $structure['matches']);

            return function (CompetitionTransactionContext $tx, Collection $rounds, Collection $matches, Collection $venues) use ($category): array {
                $this->deleteCupRounds($tx, $category, $rounds, $matches);

                return ['rounds' => [], 'matches' => []];
            };
        });
    }

    public function generateFinals(Category $category, ?User $actor = null): void
    {
        $this->generateFinalPair($category, null, $actor);
    }

    public function generateFinalsFromAccreditedDraw(Category $category, ?User $actor = null): void
    {
        $this->generateFinalPair($category, true, $actor);
    }

    private function generateFinalPair(Category $category, ?bool $requireAccredited, ?User $actor): void
    {
        $this->mutate($category, 'finals', function (Category $category, Championship $championship, array $structure) use ($requireAccredited): Closure {
            $state = null;
            $this->locks->lockEntriesAndTeams([$category->id]);
            $accredited = $requireAccredited ?? ($this->cupSchemas->forLockedCategory($category->id) === CupOfficialSchemaResolver::V2);
            if ($accredited) {
                $state = $this->cupEvidence->readLocked($category->id, $structure);
                if ($state === null) {
                    throw new ScheduleGenerationException('El cuadro de Copa no dispone de procedencia acreditada.');
                }
                $later = $state['progress']['later'];
                if ($later === []) {
                    throw new ScheduleGenerationException($state['progress']['impediments'] === []
                        ? 'Las semifinales deben estar validadas o resueltas antes de generar la final.'
                        : 'Una doble retirada en semifinal impide generar las fases posteriores.');
                }
                $winners = $later['final']['entry_ids'];
                $losers = $later['third_place']['entry_ids'];
            } else {
                [$winners, $losers] = $this->legacyFinalists($structure);
                $this->withdrawals->assertCupGenerationAllowed($category->id);
            }

            $existingFinals = $structure['rounds']->where('type', 'cup')->where('phase', 'cup')
                ->whereIn('stage', ['final', 'third_place'])->values();
            $hour = $this->schedule->finalHour($category);
            $friday = $this->window->weekends($championship, 0)['cup'][1];
            $this->assertReplaceable($existingFinals, $structure['matches']);

            return function (CompetitionTransactionContext $tx, Collection $rounds, Collection $matches, Collection $venues) use ($category, $championship, $winners, $losers, $hour, $friday, $state): array {
                $courts = $this->schedule->finalCourts($category, $championship->type);
                $this->deleteCupRounds($tx, $category, $rounds, $matches);
                $progress = $state['progress'] ?? null;
                $finalSlot = ($progress['later']['final']['withdrawal_ids'] ?? []) !== []
                    ? null : $this->availableSlots($this->schedule->slots($friday, [$hour], $venues, $courts), 1, 'Final (pistas '.implode(', ', $courts).')')[0];
                $thirdSlot = ($progress['later']['third_place']['withdrawal_ids'] ?? []) !== []
                    ? null : $this->availableSlots($this->schedule->slots($friday, [17], $venues), 1, '3º y 4º puesto')[0];

                $final = $this->insertFinalFixture($tx, $category, 'final', 'Final', 200, $winners, $finalSlot);
                $third = $this->insertFinalFixture($tx, $category, 'third_place', '3º y 4º', 201, $losers, $thirdSlot);
                if ($progress !== null) {
                    $progress['later']['final']['match_id'] = (int) $final->id;
                    $progress['later']['third_place']['match_id'] = (int) $third->id;
                    $this->cupResolutions->append($tx, $progress, $state['resolutions'], CarbonImmutable::now()->format('Y-m-d H:i:s.u'));
                    $this->cupEvidence->readLocked($category->id, $this->locks->lockRoundsAndMatches([$category->id]));
                }

                return ['rounds' => [$final->round_id, $third->round_id], 'matches' => [$final->id, $third->id],
                    'draw' => isset($state['draw']) ? (int) $state['draw']['row']['id'] : null,
                    'entries' => ['final' => $winners, 'third_place' => $losers]];
            };
        }, $actor);
    }

    private function legacyFinalists(array $structure): array
    {
        $semiRound = $structure['rounds']->where('type', 'cup')->where('phase', 'cup')->where('stage', 'semifinal')->first();
        if (! $semiRound) {
            throw new ScheduleGenerationException('No existen semifinales.');
        }
        $matches = $structure['matches']->where('round_id', $semiRound->id)->sortBy('id')->values();
        if ($matches->count() !== 2) {
            throw new ScheduleGenerationException('Las semifinales no están correctamente definidas.');
        }
        $validated = $matches->filter(fn ($match) => $match->status === GameMatchStatus::VALIDATED
            && $match->home_score !== null && $match->away_score !== null);
        if ($validated->count() !== 2) {
            throw new ScheduleGenerationException('Las semifinales deben estar validadas antes de generar la final.');
        }

        $winners = $losers = [];
        foreach ($validated as $match) {
            if ($match->home_score === $match->away_score) {
                throw new ScheduleGenerationException('Las semifinales no pueden terminar en empate.');
            }
            $homeWins = $match->home_score > $match->away_score;
            $winners[] = $homeWins ? $match->home_entry_id : $match->away_entry_id;
            $losers[] = $homeWins ? $match->away_entry_id : $match->home_entry_id;
        }

        return [$winners, $losers];
    }

    private function insertFinalFixture(CompetitionTransactionContext $tx, Category $category, string $stage, string $name, int $order, array $entries, ?array $slot): GameMatch
    {
        $round = $this->insertRound($tx, [
            'category_id' => $category->id, 'name' => $name, 'order' => $order,
            'type' => 'cup', 'phase' => 'cup', 'stage' => $stage,
        ]);

        return $this->insertMatch($tx, [
            'round_id' => $round->id, 'venue_id' => $slot['venue_id'] ?? null,
            'home_entry_id' => $entries[0], 'away_entry_id' => $entries[1],
            'scheduled_date' => $slot['scheduled_at'] ?? null, 'status' => 'scheduled',
        ]);
    }

    public function consumeConfirmedRootAbsence(Throwable $failure, array $requiredRoots): bool
    {
        $confirmed = $failure === $this->confirmedRootAbsence && $requiredRoots === $this->absenceRoots;
        $this->confirmedRootAbsence = null;
        $this->absenceRoots = [];

        return $confirmed && $failure::class === ModelNotFoundException::class && $failure->getPrevious() === null
            && isset($requiredRoots[$failure->getModel()])
            && $failure->getIds() === [$requiredRoots[$failure->getModel()]];
    }

    private function mutate(Category $category, string $operation, Closure $prepare, ?User $actor = null): void
    {
        $this->confirmedRootAbsence = null;
        $this->absenceRoots = [];
        try {
            $categoryId = (int) $category->getKey();
            $championshipId = (int) $category->championship_id;
            $scope = $operation === 'finals' ? CompetitionDestructionScope::finals($categoryId) : CompetitionDestructionScope::cup($categoryId);
            $this->prerequisites->assertSupported();
        } catch (Throwable $failure) {
            throw CompetitionTransactionFailureException::beforeStart($failure);
        }
        $lookupFailure = null;
        // Generated stage => entries this generation draws for the first time.
        $phases = [];
        $drawId = null;
        try {
            $this->transaction->run(function (CompetitionTransactionContext $tx) use ($categoryId, $championshipId, $operation, $scope, $prepare, &$lookupFailure, &$phases, &$drawId): void {
                $this->occupancy->withConflictTranslation(function () use ($tx, $categoryId, $championshipId, $operation, $scope, $prepare, &$lookupFailure, &$phases, &$drawId): void {
                    // No reader hint may precede this ancestral prefix.
                    try {
                        $championship = Championship::query()->lockForUpdate()->findOrFail($championshipId);
                        $locked = Category::query()->lockForUpdate()->findOrFail($categoryId);
                    } catch (ModelNotFoundException $missing) {
                        if ($missing::class === ModelNotFoundException::class && $missing->getPrevious() === null
                            && (($missing->getModel() === Championship::class && $missing->getIds() === [$championshipId])
                                || ($missing->getModel() === Category::class && $missing->getIds() === [$categoryId]))) {
                            // A model callback could throw the same native type.
                            // Confirm actual absence with a raw current read on
                            // this exact root, without hydrating another model.
                            $table = $missing->getModel() === Championship::class ? 'championships' : 'categories';
                            if ($tx->connection->table($table)->where('id', $missing->getIds()[0])->lockForUpdate()->first(['id']) === null) {
                                $lookupFailure = $missing;
                            }
                        }
                        throw $missing;
                    }
                    if ((int) $locked->championship_id !== $championshipId) {
                        throw new CompetitionScopeIntegrityException;
                    }
                    $this->mutationGuard->lockAndGuard($locked, OfficialResultMutationImpact::CUP_DECISIVE);
                    if (CategoryOfficialResult::query()->where('category_id', $categoryId)->cup()
                        ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
                        throw new ScheduleGenerationException('No se puede regenerar o eliminar la Copa: existe historial de resultados oficiales de Copa.');
                    }
                    $structure = $this->locks->lockRoundsAndMatches([$categoryId]);
                    // Preserve existing sports precedence; this phase cannot write.
                    $persist = $prepare($locked, $championship, $structure);
                    $evidence = $this->history->read($tx, $scope);
                    $evaluation = $this->protection->evaluate($tx, $evidence, $scope);
                    $rounds = $structure['rounds']->filter(fn (Round $round): bool => $round->type === 'cup'
                        && ($operation !== 'finals' || ($round->phase === 'cup' && in_array($round->stage, ['final', 'third_place'], true))))->values();
                    $matches = $structure['matches']->whereIn('round_id', $rounds->modelKeys())->values();
                    // Competition/evidence locks are complete. Preserve the
                    // existing venue-dependent validation before the E6 message,
                    // without deleting fixtures to test capacity.
                    $venues = $this->occupancy->lockAllVenues();
                    if ($operation === 'finals') {
                        $this->assertFinalCourtAvailable($locked, $championship, $venues);
                    }
                    if ($evaluation->outcome === CompetitiveHistoryOutcome::DENY_PROTECTED) {
                        throw $operation === 'delete' ? ScheduleMutationConflictException::protectedCup() : ScheduleMutationConflictException::protectedCalendar();
                    }
                    // Known DEFER states are rejected by assertReplaceable above.
                    if ($evaluation->outcome !== CompetitiveHistoryOutcome::ALLOW_CORE) {
                        throw new CompetitionScopeIntegrityException('unexpected_schedule_defer');
                    }
                    $tx->assertEvidence($evidence, $scope);
                    $this->assertIds($evidence->affected['categories'], [$categoryId]);
                    $this->assertIds($evidence->affected['championships'], [$championshipId]);
                    $this->assertIds($evidence->affected['rounds'], $rounds->modelKeys());
                    $this->assertIds($evidence->affected['matches'], $matches->modelKeys());
                    $this->assertIds($evidence->affected['entries'], []);
                    $this->assertIds($evidence->affected['teams_set_null'], []);
                    if (($evidence->coordinates[$categoryId]['championship_id'] ?? null) !== $championshipId) {
                        throw new CompetitionScopeIntegrityException;
                    }
                    foreach ($rounds as $round) {
                        if ((int) $round->category_id !== $categoryId) {
                            throw new CompetitionScopeIntegrityException;
                        }
                    }
                    $this->assertCurrentSet($categoryId, $operation, $rounds->modelKeys(), $matches->modelKeys());
                    $inserted = $persist($tx, $rounds, $matches, $venues);
                    $this->assertCurrentSet($categoryId, $operation, $inserted['rounds'], $inserted['matches']);
                    $drawId = $inserted['draw'] ?? null;
                    foreach ($inserted['entries'] ?? [] as $stage => $entries) {
                        $replaced = $matches->whereIn('round_id', $rounds->where('stage', $stage)->modelKeys());
                        $phases[$stage] = collect($entries)->diff($replaced->pluck('home_entry_id')->merge($replaced->pluck('away_entry_id')))->values()->all();
                    }
                });
            }, reportPreflightFailure: true);
        } catch (Throwable $failure) {
            // E6 only returns this SAME ordinary exception after confirmed clean
            // rollback. SQL/integrity/finalization failures produce a different
            // wrapper, so neither uncertainty nor cleanup failure earns a receipt.
            if ($lookupFailure !== null && $failure === $lookupFailure) {
                $this->confirmedRootAbsence = $lookupFailure;
                $this->absenceRoots = [Category::class => $categoryId, Championship::class => $championshipId];
            }
            throw $failure;
        }
        $this->notifier->cupPhasesGenerated($categoryId, $phases, $drawId, $actor);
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

    private function assertCurrentSet(int $categoryId, string $operation, array $roundIds, array $matchIds): void
    {
        $query = Round::query()->where('category_id', $categoryId)->where('type', 'cup');
        if ($operation === 'finals') {
            $query->where('phase', 'cup')->whereIn('stage', ['final', 'third_place']);
        }
        $actualRounds = $query->orderBy('id')->pluck('id')->all();
        $this->assertIds($actualRounds, $roundIds);
        $this->assertIds(GameMatch::query()->whereIn('round_id', $actualRounds)->orderBy('id')->pluck('id')->all(), $matchIds);
    }

    private function assertReplaceable(Collection $rounds, Collection $matches): void
    {
        $matches = $matches->whereIn('round_id', $rounds->modelKeys());
        $this->withdrawals->assertMatchesReplaceable($matches->modelKeys(), cup: true);
        foreach ($matches as $match) {
            if ($match->status !== GameMatchStatus::SCHEDULED
                || $match->home_score !== null || $match->away_score !== null
                || $match->winner_entry_id !== null || $match->submitted_by !== null || $match->validated_by !== null) {
                throw new ScheduleGenerationException('No se puede reemplazar o eliminar la Copa: hay resultados o cambios de estado con historia que debe conservarse.');
            }
        }
        foreach (['match_result_reports', 'match_reschedule_requests'] as $table) {
            if (DB::table($table)->whereIn('game_match_id', $matches->modelKeys())
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
                throw new ScheduleGenerationException('No se puede reemplazar o eliminar la Copa: hay informes de resultado o solicitudes de reprogramación.');
            }
        }
    }

    private function assertFinalCourtAvailable(Category $category, Championship $championship, Collection $venues): void
    {
        $courts = $this->schedule->finalCourts($category, $championship->type);
        if (count($courts) === 1 && $venues->where('court_number', $courts[0])->isEmpty()) {
            throw new ScheduleGenerationException("Falta la pista {$courts[0]} obligatoria para la Final. Configura su número de pista.");
        }
    }

    private function availableSlots(array $candidates, int $required, string $stage): array
    {
        $slots = array_slice($this->occupancy->availableSlots($candidates), 0, $required);
        if (count($slots) < $required) {
            throw new ScheduleGenerationException("No hay pistas permitidas libres para {$stage} en el viernes reservado de Copa. Revisa la ocupación y los números de pista.");
        }
        foreach ($slots as $slot) {
            $this->timePolicy->assertCanonicalStart($slot['scheduled_at']);
        }

        return $slots;
    }

    /** Builder deletes intentionally require the audited, extension-free model graph. */
    private function deleteCupRounds(CompetitionTransactionContext $tx, Category $category, Collection $rounds, Collection $matches): void
    {
        $tx->assertActive();
        $deletedMatches = $deletedRounds = 0;
        foreach ($rounds->sortBy('id') as $round) {
            $ids = $matches->where('round_id', $round->id)->modelKeys();
            $affected = GameMatch::query()->where('round_id', $round->id)->whereKey($ids)->delete();
            $this->prerequisites->assertAffectedRows($affected, $ids);
            $deletedMatches += $affected;
            if (GameMatch::query()->where('round_id', $round->id)->exists()) {
                throw new CompetitionScopeIntegrityException;
            }
            $affected = Round::query()->whereKey($round->id)->where('category_id', $category->id)
                ->where('type', 'cup')->where('phase', $round->phase)->where('stage', $round->stage)->delete();
            $this->prerequisites->assertAffectedRows($affected, [$round->id]);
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

    /** Same unit as the fixtures: the draw exists exactly when its semifinals do. */
    private function insertDrawSource(CompetitionTransactionContext $tx, Category $category, CupQualification $qualification,
        Round $semiRound, array $fixtures, User $actor, int $sequence): int
    {
        $tx->assertActive();
        $payload = CupDrawSourceV1::payload($qualification->category, $qualification->league, $qualification->classification,
            $qualification->participants, $qualification->renunciations, $sequence, (int) $semiRound->id, $fixtures);
        $bytes = CupDrawSourceV1::encode($payload);
        // Identity after every sporting and venue lock; requires an active administrator.
        $identity = $this->locks->lockIdentitySources([], $actor);
        $row = [
            'category_id' => (int) $category->id, 'draw_sequence' => $sequence,
            'league_official_result_id' => $qualification->league['official_result_id'],
            'semifinal_round_id' => (int) $semiRound->id, 'source_schema' => CupDrawSourceV1::SCHEMA,
            'canonical_payload' => $bytes, 'payload_digest' => hash('sha256', $bytes),
            'actor_user_id' => (int) $identity->actor->id, 'actor_name_snapshot' => $this->actors->snapshot($identity->actor),
            'recorded_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.u'),
        ];
        $id = $tx->connection->table('cup_draw_sources')->insertGetId($row);
        $stored = (array) $tx->connection->table('cup_draw_sources')->where('id', $id)->first();
        foreach ($row as $field => $value) {
            if ((string) $stored[$field] !== (string) $value) {
                throw new CompetitionScopeIntegrityException('inserted_cup_draw_source');
            }
        }
        CupDrawSourceV1::decode($stored['canonical_payload']);

        return (int) $id;
    }

    private function insertRound(CompetitionTransactionContext $tx, array $attributes): Round
    {
        $round = Round::create($attributes);
        $this->assertPersisted($tx, $round, $attributes);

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
}
