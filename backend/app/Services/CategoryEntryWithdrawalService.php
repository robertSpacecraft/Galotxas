<?php

namespace App\Services;

use App\Enums\OfficialResultMutationImpact;
use App\Exceptions\CategoryEntryIntegrityException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\CategoryOfficialResult;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\LeagueIncident\LeagueIncidentEvidence;
use App\Services\LeagueCompetition\LeagueSnapshotProjection;
use App\Services\LeagueCompetition\LeagueWithdrawalObservation;
use App\Services\Notifications\CompetitionNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Operational caller since G0.4: Admin\CategoryEntryWithdrawalController.
 *
 * A caller using an ambient transaction must acquire the category lock before
 * its first consistent read (notably championship modality). Savepoints cannot
 * reset an existing REPEATABLE READ snapshot. Mutable competition/evidence rows
 * are reread with current, locking reads during confirmation.
 */
class CategoryEntryWithdrawalService
{
    private const RESULT_FIELDS = ['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'];

    public const SCHEDULE_TIMEZONE = 'Europe/Madrid';

    public function __construct(
        private readonly CategoryEntryService $entries,
        private readonly OfficialResultMutationGuard $guard,
        private readonly GameMatchResultRevisionWriter $revisions,
        private readonly MatchParticipantTransaction $transaction,
        private readonly LeagueProvenance $provenance,
        private readonly LeagueWithdrawalObservation $observations,
        private readonly CompetitionNotifier $notifier,
    ) {}

    /** Establish the observed boundary as a separate authorized operation before preview. */
    public function establishLegacyBoundary(int $categoryId, User $actor): void
    {
        $this->transaction->run(function () use ($categoryId, $actor): void {
            $category = new Category;
            $category->id = $categoryId;
            $this->entries->lockForParticipantMutation($category);
            $state = $this->snapshot($categoryId, 0, true);
            $this->assertNoCup($state);
            $currentActor = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $this->require($currentActor !== null && $currentActor->active && $currentActor->role === 'admin', 'La retirada requiere un administrador activo.');
            $chain = $this->provenance->read($categoryId, true);
            if ($chain['genesis'] === null) {
                $this->provenance->establish($categoryId, $state['category'][0]['championship_id'], $state['championship'][0]['type'],
                    'legacy_boundary', $currentActor, [
                        'scope' => 'withdrawal_preparation', 'round_ids' => array_column($state['rounds'], 'id'),
                        'fixture_ids' => array_column($state['matches'], 'id'),
                    ]);
            }
        });
    }

    /**
     * Read-only summary. IDs are sorted; legacy selection is explicit and bound
     * into the digest. Dates describe the proposal, never whether it was played.
     *
     * @param  list<int>  $legacyAnnulledIds
     * @return array{category_id: int, entry_id: int, affected_player_id: ?int, legacy_annulled_ids: list<int>, schedule_timezone: string, preserved: array, proposed_not_played: array, proposed_legacy_annulled: array, cancelled: array, blocked: array, special_verification_match_ids: list<int>, requires_special_verification: bool, eligible: bool, digest: string}
     */
    public function preview(int $categoryId, int $entryId, ?int $affectedPlayerId = null, array $legacyAnnulledIds = []): array
    {
        $legacyAnnulledIds = $this->ids($legacyAnnulledIds);

        return DB::transaction(function () use ($categoryId, $entryId, $affectedPlayerId, $legacyAnnulledIds): array {
            $category = Category::query()->findOrFail($categoryId, ['id', 'archived_at']);
            $this->guard->assertAllowed(new OfficialResultLock(
                $category,
                CategoryOfficialResult::query()->where('category_id', $categoryId)->where('status', 'official')->get(['id', 'category_id', 'competition_part', 'status']),
            ), OfficialResultMutationImpact::PARTICIPANTS);

            $state = $this->snapshot($categoryId, $entryId, false);

            return $this->analyse($state, $entryId, $affectedPlayerId, $legacyAnnulledIds, CarbonImmutable::now(), false);
        });
    }

    /**
     * Round-trip the complete proposed_not_played IDs; these attest to the whole
     * set, rather than selecting fixtures. The service derives all changes again.
     * An empty set also requires explicit confirmation. Exact retries return the
     * original record; different actor/reason/member/digest/sets fail closed.
     * Past/undated proposals additionally require an explicit attestation after
     * administrative verification; this never bypasses a result/report blocker.
     *
     * @param  list<int>  $confirmedNotPlayedIds
     * @param  list<int>  $legacyAnnulledIds
     */
    public function confirm(
        int $categoryId,
        int $entryId,
        User $actor,
        string $reason,
        string $expectedDigest,
        bool $confirmAllNotPlayed,
        array $confirmedNotPlayedIds,
        ?int $affectedPlayerId = null,
        array $legacyAnnulledIds = [],
        bool $attestPastOrUndatedNotPlayed = false,
        ?int $confirmationVersion = null,
    ): CategoryEntryWithdrawal {
        $this->require($confirmationVersion === null || in_array($confirmationVersion, [2, LeagueWithdrawalObservation::VERSION], true), 'La versión de confirmación no es válida.');
        $reason = trim($reason);
        $this->require($reason !== '' && preg_match('/[^\s]/u', $reason) === 1, 'El motivo de retirada es obligatorio.');
        $this->require($confirmAllNotPlayed, 'Debes confirmar expresamente que todos los partidos propuestos no se disputaron.');
        $this->require(preg_match('/^[a-f0-9]{64}$/D', $expectedDigest) === 1, 'La huella de previsualización no es válida.');
        $confirmedNotPlayedIds = $this->ids($confirmedNotPlayedIds);
        $legacyAnnulledIds = $this->ids($legacyAnnulledIds);

        $confirmed = $this->transaction->run(function () use ($categoryId, $entryId, $actor, $reason, $expectedDigest, $confirmedNotPlayedIds, $affectedPlayerId, $legacyAnnulledIds, $attestPastOrUndatedNotPlayed, $confirmationVersion): CategoryEntryWithdrawal {
            $category = new Category;
            $category->id = $categoryId;
            $this->entries->lockForParticipantMutation($category);
            $state = $this->snapshot($categoryId, $entryId, true);
            $entry = $this->identity($state, $entryId, $affectedPlayerId);
            $this->assertNoCup($state);
            $currentActor = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $this->require($currentActor !== null && $currentActor->active && $currentActor->role === 'admin', 'La retirada requiere un administrador activo.');

            $withdrawals = collect($state['withdrawals'])->where('category_entry_id', $entryId);
            $this->require(($entry['status'] === CategoryEntryService::WITHDRAWN) === ($withdrawals->count() === 1), 'El estado de la entrada y su retirada no son coherentes.');
            if ($withdrawals->isNotEmpty()) {
                $existing = $withdrawals->sole();
                $evidence = collect($state['withdrawal_matches'])->where('withdrawal_id', $existing['id']);
                $marker = collect($state['confirmation_versions'])->firstWhere('withdrawal_id', $existing['id']);
                $storedVersion = $marker['confirmation_version'] ?? 2;
                $this->require($confirmationVersion === null || $confirmationVersion === $storedVersion, 'La versión no coincide con la retirada ya registrada.');
                $observation = $this->observations->read($categoryId, $existing,
                    $this->observations->causes($evidence->values()->all()),
                    $storedVersion === 2 ? ['genesis' => null, 'manifests' => []] : $this->provenance->read($categoryId, true), true);
                $this->require(
                    $existing['confirmed_digest'] === $expectedDigest
                    && (int) $existing['actor_user_id'] === (int) $actor->id
                    && $existing['reason'] === $reason
                    && $existing['affected_player_id'] === $affectedPlayerId
                    && $this->ids($evidence->where('action', 'not_played')->pluck('game_match_id')->all()) === $confirmedNotPlayedIds
                    && $this->ids($evidence->where('action', 'legacy_annulled')->pluck('game_match_id')->all()) === $legacyAnnulledIds,
                    'La confirmación no coincide con la retirada ya registrada.',
                );
                // Replay against the original decision time: a future fixture
                // becoming overdue later must not invalidate an exact retry.
                $originalDecisionTime = CarbonImmutable::parse($existing['withdrawn_at'], config('app.timezone'));
                $requiresSpecialVerification = $observation !== null
                    ? $observation['special_verification_match_ids'] !== []
                    : $evidence->where('action', 'not_played')->contains(function (array $row) use ($state, $originalDecisionTime): bool {
                        $match = collect($state['matches'])->firstWhere('id', $row['game_match_id']);

                        return $this->scheduleTiming($match, $originalDecisionTime)['schedule_timing'] !== 'future';
                    });
                $this->assertSpecialAttestation($requiresSpecialVerification, $attestPastOrUndatedNotPlayed);

                $instrumented = DB::table('game_match_result_revisions')->whereIn('game_match_id', $evidence->pluck('game_match_id'))
                    ->orderBy('game_match_id')->orderBy('revision_sequence')->lockForUpdate()->get();
                // Old withdrawals remain old; never fabricate their revisions.
                // Once instrumented evidence exists, every causal match must agree.
                if ($observation !== null || $instrumented->isNotEmpty()) {
                    foreach ($evidence->sortBy('game_match_id') as $row) {
                        $match = GameMatch::query()->whereKey($row['game_match_id'])->lockForUpdate()->firstOrFail();
                        $chain = $this->revisions->verifiedChain($match, $this->revisions->state($match));
                        $this->require(collect($chain)->contains(fn (array $revision): bool => $revision['cause_withdrawal_id'] === $existing['id']
                            && $revision['event_kind'] === 'withdrawal_'.$row['action']), 'La evidencia de revisión de la retirada es incoherente.');
                    }
                }

                return CategoryEntryWithdrawal::query()->lockForUpdate()->findOrFail($existing['id']);
            }

            $this->require(($confirmationVersion ?? LeagueWithdrawalObservation::VERSION) === LeagueWithdrawalObservation::VERSION,
                'Vuelve a previsualizar la retirada con el contrato v3.');
            $decisionTime = CarbonImmutable::now();
            $preview = $this->analyse($state, $entryId, $affectedPlayerId, $legacyAnnulledIds, $decisionTime, true);
            $this->require(hash_equals($preview['digest'], $expectedDigest), 'La previsualización ha caducado; vuelve a previsualizar.');
            $this->require($preview['eligible'], 'Hay partidos bloqueados que deben resolverse antes de retirar la entrada.');
            $this->require(array_column($preview['proposed_not_played'], 'id') === $confirmedNotPlayedIds, 'La confirmación no coincide con el conjunto completo propuesto.');
            $this->assertSpecialAttestation($preview['requires_special_verification'], $attestPastOrUndatedNotPlayed);

            $proposals = collect(array_merge($preview['proposed_not_played'], $preview['proposed_legacy_annulled']))->sortBy('id');
            $beforeStates = [];
            foreach ($proposals as $proposal) {
                $currentMatch = GameMatch::query()->whereKey($proposal['id'])->lockForUpdate()->firstOrFail();
                $beforeStates[$proposal['id']] = $this->revisions->before($currentMatch);
            }
            $operationId = (string) Str::uuid();
            $withdrawal = CategoryEntryWithdrawal::query()->create([
                'category_entry_id' => $entryId,
                'actor_user_id' => $actor->id,
                'affected_player_id' => $affectedPlayerId,
                'reason' => $reason,
                'confirmed_digest' => $expectedDigest,
                'withdrawn_at' => $decisionTime,
            ]);
            $causes = [];
            foreach ($proposals as $proposal) {
                $match = collect($state['matches'])->firstWhere('id', $proposal['id']);
                $evidence = [
                    'withdrawal_id' => $withdrawal->id,
                    'game_match_id' => $match['id'],
                    'action' => $proposal['action'],
                    'previous_status' => $match['status'],
                ];
                foreach (self::RESULT_FIELDS as $field) {
                    $evidence['previous_'.$field] = $match[$field];
                }
                CategoryEntryWithdrawalMatch::query()->create($evidence);
                $causes[] = $evidence;
                $changedMatch = GameMatch::query()->lockForUpdate()->findOrFail($match['id']);
                $changedMatch->update(array_merge(
                    ['status' => 'cancelled'], array_fill_keys(self::RESULT_FIELDS, null),
                ));
                $this->revisions->append($changedMatch, $beforeStates[$match['id']], 'withdrawal_'.$proposal['action'], $actor,
                    ['withdrawal_id' => (int) $withdrawal->id], $operationId);
            }
            CategoryEntry::query()->lockForUpdate()->findOrFail($entryId)->update(['status' => CategoryEntryService::WITHDRAWN]);

            $this->observations->append((int) $withdrawal->id, $categoryId, $entryId, $preview['provenance'],
                $currentActor, $this->observations->causes($causes), array_map(
                    static fn (array $proposal) => array_intersect_key($proposal, ['id' => true, 'scheduled_date' => true]),
                    $preview['proposed_not_played'],
                ), $expectedDigest);

            return $withdrawal;
        });
        // An exact retry returns the stored record and is not a new event.
        if ($confirmed->wasRecentlyCreated) {
            $this->notifier->leagueEntryWithdrawn($confirmed, $categoryId, $actor);
        }

        return $confirmed;
    }

    private function analyse(array $state, int $entryId, ?int $affectedPlayerId, array $legacyIds, CarbonImmutable $asOf, bool $lock): array
    {
        $entry = $this->identity($state, $entryId, $affectedPlayerId);
        $this->require($entry['status'] === CategoryEntryService::APPROVED && ! collect($state['withdrawals'])->contains('category_entry_id', $entryId), 'La entrada no está aprobada o ya tiene una retirada.');
        $this->assertNoCup($state);
        $context = $this->observations->context($state, $entryId, $lock);
        $summary = [
            'version' => LeagueWithdrawalObservation::VERSION, 'provenance' => $context,
            'category_id' => $entry['category_id'], 'entry_id' => $entryId,
            'affected_player_id' => $affectedPlayerId, 'legacy_annulled_ids' => $legacyIds,
            'schedule_timezone' => self::SCHEDULE_TIMEZONE,
            'preserved' => [], 'proposed_not_played' => [], 'proposed_legacy_annulled' => [], 'cancelled' => [], 'blocked' => [],
        ];
        $involved = collect($state['matches'])->filter(fn (array $match): bool => in_array($entryId, [$match['home_entry_id'], $match['away_entry_id']], true));
        $this->require(collect($legacyIds)->diff($involved->where('status', 'validated')->pluck('id'))->isEmpty(), 'Sólo se pueden seleccionar resultados validados de esta entrada para anulación legacy.');
        foreach ($involved as $match) {
            $reason = $this->matchBlocker($state, $match);
            $item = array_diff_key($match, array_flip(['occupancy_guard', 'created_at', 'updated_at']));
            $item += $this->scheduleTiming($match, $asOf);
            $item['reports'] = collect($state['reports'])->where('game_match_id', $match['id'])->values()->all();
            $item['reschedule_requests'] = collect($state['requests'])->where('game_match_id', $match['id'])->values()->all();
            if ($reason !== null) {
                $summary['blocked'][] = $item + ['reason' => $reason];
            } elseif ($match['status'] === 'validated') {
                $selected = in_array($match['id'], $legacyIds, true);
                $summary[$selected ? 'proposed_legacy_annulled' : 'preserved'][] = $item + ['action' => $selected ? 'legacy_annulled' : 'preserve'];
            } elseif ($match['status'] === 'cancelled') {
                $summary['cancelled'][] = $item;
            } else {
                $requiresSpecialVerification = $item['schedule_timing'] !== 'future';
                $summary['proposed_not_played'][] = $item + [
                    'action' => 'not_played',
                    'requires_special_verification' => $requiresSpecialVerification,
                    'verification_notice' => $requiresSpecialVerification
                        ? 'Fecha pasada o ausente: requiere verificación administrativa especial de que no se disputó.'
                        : null,
                ];
            }
        }
        $summary['special_verification_match_ids'] = array_column(array_filter($summary['proposed_not_played'], fn (array $proposal): bool => $proposal['requires_special_verification']), 'id');
        $summary['requires_special_verification'] = $summary['special_verification_match_ids'] !== [];
        $summary['requires_boundary'] = $context['genesis_id'] === null;
        $summary['eligible'] = $summary['blocked'] === [] && ! $summary['requires_boundary'];
        $summary['digest'] = ResultRevisionCanonicalJson::digest([
            'version' => LeagueWithdrawalObservation::VERSION, 'state' => $state, 'decision' => $summary,
        ]);

        return $summary;
    }

    private function scheduleTiming(array $match, CarbonImmutable $asOf): array
    {
        // Raw database components are Madrid civil time, even when app.timezone
        // is UTC. Parse in that zone; never convert them from a UTC instant.
        $scheduledAt = $match['scheduled_date'] === null
            ? null
            : CarbonImmutable::parse($match['scheduled_date'], self::SCHEDULE_TIMEZONE);

        return [
            'scheduled_at' => CompetitionScheduleDateTimeFormatter::format($scheduledAt),
            // At the exact start instant, include the fixture in special review.
            'schedule_timing' => $scheduledAt === null ? 'undated' : ($scheduledAt->lte($asOf) ? 'past' : 'future'),
        ];
    }

    private function assertSpecialAttestation(bool $required, bool $attested): void
    {
        $this->require(! $required || $attested, 'Debes acreditar expresamente, tras su verificación administrativa especial, que los partidos con fecha pasada o ausente no se disputaron.');
    }

    private function identity(array $state, int $entryId, ?int $affectedPlayerId): array
    {
        $entry = collect($state['entries'])->firstWhere('id', $entryId);
        $this->require($entry !== null && $entry['category_id'] === $state['category'][0]['id'], 'La entrada no pertenece a la categoría indicada.');
        $singles = $state['championship'][0]['type'] === 'singles';
        $this->require(in_array($state['championship'][0]['type'], ['singles', 'doubles'], true), 'La modalidad no es válida.');
        $this->require($singles
            ? $entry['entry_type'] === 'player' && $entry['player_id'] !== null && $entry['team_id'] === null
            : $entry['entry_type'] === 'team' && $entry['team_id'] !== null && $entry['player_id'] === null,
            'La identidad de la entrada no coincide con la modalidad.');
        $players = [$entry['player_id']];
        if (! $singles) {
            $team = collect($state['teams'])->firstWhere('id', $entry['team_id']);
            $this->require($team !== null && $team['category_id'] === $entry['category_id'], 'El equipo no pertenece a esta categoría.');
            $members = collect($state['members'])->where('team_id', $entry['team_id']);
            $players = $members->pluck('player_id')->all();
            $this->require(count($players) === 2 && count(array_unique($players)) === 2 && $members->pluck('role_in_team')->sort()->values()->all() === ['back', 'front'], 'La composición del equipo no es coherente.');
        }
        $this->require($affectedPlayerId === null || in_array($affectedPlayerId, $players, true), 'El jugador afectado no pertenece a la entrada.');
        foreach ($players as $playerId) {
            $this->require(collect($state['players'])->contains('id', $playerId)
                && collect($state['registrations'])->where('player_id', $playerId)->where('status', 'approved')->count() === 1,
                'Los participantes deben conservar su inscripción aprobada en la categoría.');
        }

        return $entry;
    }

    private function assertNoCup(array $state): void
    {
        $this->require(! collect($state['rounds'])->contains(fn (array $round): bool => $round['type'] === 'cup' || $round['phase'] === 'cup'), 'No se puede retirar una entrada cuando existe una ronda de Copa.');
    }

    private function matchBlocker(array $state, array $match): ?string
    {
        $round = collect($state['rounds'])->firstWhere('id', $match['round_id']);
        $entries = collect($state['entries'])->keyBy('id');
        if ($round === null || $round['category_id'] !== $state['category'][0]['id']
            || $round['type'] !== 'league' || ! in_array($round['phase'], [null, 'league'], true)
            || ! in_array($round['stage'], [null, 'matchday'], true)
            || $match['home_entry_id'] === $match['away_entry_id']) {
            return 'inconsistent_fixture';
        }
        foreach (['home_entry_id', 'away_entry_id'] as $side) {
            $entry = $entries->get($match[$side]);
            if ($entry === null || $entry['category_id'] !== $round['category_id'] || ! in_array($entry['status'], ['approved', 'withdrawn'], true)) {
                return 'inconsistent_participants';
            }
            try {
                $this->identity($state, $entry['id'], null);
            } catch (CategoryEntryIntegrityException) {
                return 'inconsistent_participants';
            }
            if (($entry['status'] === 'withdrawn') !== (collect($state['withdrawals'])->where('category_entry_id', $entry['id'])->count() === 1)) {
                return 'inconsistent_participants';
            }
        }
        // G0.4: an audited resolution covers exactly its own row, by value.
        // G0.5b-FIX M01: a closure counts only with a verified causal anchor.
        $coverage = LeagueIncidentEvidence::coverage($state['category'][0]['id'], $match['id'], $state['reports'], $state['requests'],
            $state['incident_resolutions'], $state['revisions']);
        if ($coverage['inconsistent']) {
            return 'inconsistent_incident_resolution';
        }
        $requests = collect($state['requests'])->where('game_match_id', $match['id'])
            ->reject(fn (array $request): bool => in_array($request['id'], $coverage['request_ids'], true));
        if ($requests->contains(fn (array $request): bool => $request['status'] !== 'validated')) {
            return 'pending_reschedule';
        }
        if ($requests->isNotEmpty() && ($requests->count() !== 2
            || $requests->pluck('side')->sort()->values()->all() !== ['away', 'home']
            || $requests->pluck('requested_scheduled_date')->unique()->count() !== 1
            || $requests->pluck('requested_venue_id')->unique()->count() !== 1
            || $requests->contains(fn (array $request): bool => ! $this->sideContainsAuthor($state, $match, $request)))) {
            return 'inconsistent_reschedule';
        }
        if (in_array($match['status'], ['submitted', 'under_review'], true)) {
            return 'unresolved_result';
        }
        $reports = collect($state['reports'])->where('game_match_id', $match['id']);
        $previousWithdrawal = collect($state['withdrawal_matches'])->firstWhere('game_match_id', $match['id']);
        // A validated live result resolves its historical reports, including a
        // conflict later adjudicated by an administrator. An earlier withdrawal
        // also retains its immutable reports when the other entry later leaves.
        // Reports closed as an incident do not prove that the fixture was not
        // played: the withdrawal still requires its collective declaration.
        $resolvedReports = $match['status'] === 'validated'
            || ($match['status'] === 'cancelled' && ($previousWithdrawal['action'] ?? null) === 'legacy_annulled')
            || ($reports->isNotEmpty() && $reports->pluck('id')->diff($coverage['report_ids'])->isEmpty());
        if ($reports->isNotEmpty() && (! $resolvedReports
            || $reports->pluck('side')->unique()->count() !== $reports->count()
            || $reports->contains(fn (array $report): bool => ! $this->sideContainsAuthor($state, $match, $report)))) {
            return 'unresolved_reports';
        }
        if ($previousWithdrawal !== null && $match['status'] !== 'cancelled') {
            return 'inconsistent_withdrawal_evidence';
        }
        if ($match['status'] === 'validated') {
            if ($match['home_score'] === null || $match['away_score'] === null
                || min($match['home_score'], $match['away_score']) < 0 || $match['home_score'] === $match['away_score']
                || $match['winner_entry_id'] !== ($match['home_score'] > $match['away_score'] ? $match['home_entry_id'] : $match['away_entry_id'])) {
                return 'inconsistent_validated_result';
            }

            return null;
        }
        if (! in_array($match['status'], ['scheduled', 'postponed', 'cancelled'], true)
            || collect(self::RESULT_FIELDS)->contains(fn (string $field): bool => $match[$field] !== null)) {
            return 'ambiguous_result';
        }
        // G0.5b-FIX H02: once this entry is withdrawn the guard freezes the
        // fixture, so an ordinary cancellation without a withdrawal cause would
        // stay unresolved forever. Restore it by the ordinary administrative
        // route first; a withdrawal-caused cancellation is retained as is.
        if ($match['status'] === 'cancelled' && $previousWithdrawal === null) {
            return 'ordinary_cancellation';
        }

        return null;
    }

    private function sideContainsAuthor(array $state, array $match, array $evidence): bool
    {
        if (! in_array($evidence['side'], ['home', 'away'], true)) {
            return false;
        }
        $entry = collect($state['entries'])->firstWhere('id', $match[$evidence['side'].'_entry_id']);
        $playerIds = $entry['entry_type'] === 'player'
            ? [$entry['player_id']]
            : collect($state['members'])->where('team_id', $entry['team_id'])->pluck('player_id')->all();
        $player = collect($state['players'])->firstWhere('id', $evidence['player_id']);

        return in_array($evidence['player_id'], $playerIds, true) && $player !== null && $player['user_id'] === $evidence['user_id'];
    }

    /** Raw projections are shared by preview and the authoritative confirmation. */
    private function snapshot(int $categoryId, int $entryId, bool $lock): array
    {
        $read = fn (Builder $query, array $shape, bool $current = true): array => LeagueSnapshotProjection::rows($query, $shape, $lock && $current);
        $state['category'] = $read(DB::table('categories')->where('id', $categoryId), [
            'championship_id' => 'int', 'archived_at' => '?string', 'status' => 'string',
        ]);
        // Championship is above category in the lock order.
        $state['championship'] = $read(DB::table('championships')->where('id', $state['category'][0]['championship_id']), ['type' => 'string'], false);
        $state['official'] = $read(DB::table('category_official_results')->where('category_id', $categoryId), ['status' => 'string', 'version' => 'int', 'source_digest' => 'string']);
        $state['rounds'] = $read(DB::table('rounds')->where('category_id', $categoryId), array_diff_key(LeagueSnapshotProjection::shape('rounds'), ['name' => true]));
        $state['matches'] = $read(DB::table('game_matches')->where(fn (Builder $query) => $query
            ->whereIn('round_id', array_column($state['rounds'], 'id'))->orWhere('home_entry_id', $entryId)->orWhere('away_entry_id', $entryId)), LeagueSnapshotProjection::shape('matches'));
        $state['entries'] = $read(DB::table('category_entries')->where(fn (Builder $query) => $query->where('category_id', $categoryId)
            ->orWhereIn('id', array_merge(array_column($state['matches'], 'home_entry_id'), array_column($state['matches'], 'away_entry_id')))), LeagueSnapshotProjection::shape('entries'));
        $state['teams'] = $read(DB::table('teams')->where(fn (Builder $query) => $query->where('category_id', $categoryId)->orWhereIn('id', array_column($state['entries'], 'team_id'))), ['category_id' => '?int']);
        $state['members'] = $read(DB::table('team_members')->whereIn('team_id', array_column($state['teams'], 'id')), LeagueSnapshotProjection::shape('members'));
        $state['registrations'] = $read(DB::table('category_registrations')->where('category_id', $categoryId), ['player_id' => 'int', 'status' => 'string']);
        $state['players'] = $read(DB::table('players')->whereIn('id', array_merge(array_column($state['entries'], 'player_id'), array_column($state['members'], 'player_id'))), LeagueSnapshotProjection::shape('players'));
        $matchIds = array_column($state['matches'], 'id');
        $state['reports'] = $read(DB::table('match_result_reports')->whereIn('game_match_id', $matchIds), LeagueSnapshotProjection::shape('reports'));
        $state['requests'] = $read(DB::table('match_reschedule_requests')->whereIn('game_match_id', $matchIds), LeagueSnapshotProjection::shape('requests'));
        $state['incident_resolutions'] = $read(DB::table('league_incident_resolutions')->where(fn (Builder $query) => $query
            ->whereIn('game_match_id', $matchIds)->orWhereIn('result_report_id', array_column($state['reports'], 'id'))
            ->orWhereIn('reschedule_request_id', array_column($state['requests'], 'id'))), LeagueIncidentEvidence::ROW);
        $state['revisions'] = $read(DB::table('game_match_result_revisions')->whereIn('game_match_id', $matchIds), LeagueIncidentEvidence::ANCHOR_SHAPE);
        $state['withdrawals'] = $read(DB::table('category_entry_withdrawals')->whereIn('category_entry_id', array_column($state['entries'], 'id')), LeagueSnapshotProjection::shape('withdrawals'));
        $state['withdrawal_matches'] = $read(DB::table('category_entry_withdrawal_matches')->where(fn (Builder $query) => $query->whereIn('withdrawal_id', array_column($state['withdrawals'], 'id'))->orWhereIn('game_match_id', $matchIds)), LeagueSnapshotProjection::shape('withdrawalMatches'));
        $withdrawalIds = array_column($state['withdrawals'], 'id');
        $state['observations'] = $read(DB::table('category_entry_withdrawal_observations')->whereIntegerInRaw('withdrawal_id', $withdrawalIds), [
            'withdrawal_id' => 'int', 'category_id' => 'int', 'genesis_id' => 'int', 'genesis_digest' => 'string',
            'generation_context' => 'string', 'manifest_id' => '?int', 'manifest_digest' => '?string',
            'confirmation_version' => '?int', 'observation_digest' => 'string',
        ]);
        $versions = DB::table('category_entry_withdrawal_confirmation_versions')->whereIntegerInRaw('withdrawal_id', $withdrawalIds);
        $state['confirmation_versions'] = ($lock ? $versions->lockForUpdate() : $versions)->orderBy('withdrawal_id')
            ->get(['withdrawal_id', 'confirmation_version'])
            ->map(fn ($row) => LeagueSnapshotProjection::normalize((array) $row, ['withdrawal_id' => 'int', 'confirmation_version' => 'int']))
            ->all();

        return $state;
    }

    /** @return list<int> */
    private function ids(array $ids): array
    {
        $this->require(array_is_list($ids) && count(array_unique($ids, SORT_REGULAR)) === count($ids)
            && collect($ids)->every(fn ($id): bool => is_int($id) && $id > 0), 'El conjunto de partidos debe contener identificadores enteros únicos.');
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new CategoryEntryIntegrityException($message, 'withdrawal');
        }
    }
}
