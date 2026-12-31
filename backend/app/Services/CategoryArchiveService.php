<?php

namespace App\Services;

use App\Enums\GameMatchStatus;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class CategoryArchiveService
{
    public const ARCHIVE = 'archived';

    public const REACTIVATE = 'reactivated';

    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly CompetitiveHistoryEvidenceReader $history,
        private readonly CompetitiveHistoryProtection $protection,
        private readonly OfficialResultLockService $locks,
        private readonly OfficialResultMutationGuard $guard,
        private readonly GameMatchResultRevisionWriter $revisions,
        private readonly VenueOccupancyPolicy $occupancy,
        private readonly VenueOccupancyService $reservations,
        private readonly OfficialResultActorSnapshotService $actors,
    ) {}

    public function preview(Category $category, string $action, User $actor): array
    {
        $this->actors->snapshot(User::query()->find($actor->id));

        return $this->transaction->run(fn (CompetitionTransactionContext $tx): array => $this->inspect($tx, $category, $action));
    }

    public function confirm(Category $category, string $action, User $actor, string $reason, string $digest): void
    {
        $reason = trim($reason);
        if (! preg_match('/[^\s]/u', $reason) || mb_strlen($reason) > 1000 || ! preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            throw new InvalidArgumentException('Indica un motivo válido y confirma la previsualización.');
        }

        $this->transaction->run(function (CompetitionTransactionContext $tx) use ($category, $action, $actor, $reason, $digest): void {
            $preview = $this->inspect($tx, $category, $action);
            if (! hash_equals($preview['digest'], $digest)) {
                throw new InvalidArgumentException('La previsualización ha caducado. Vuelve a revisar la operación.');
            }
            if ($preview['blockers'] !== []) {
                throw new InvalidArgumentException('La operación tiene impedimentos. Vuelve a revisar la previsualización.');
            }

            // MariaDB can wait for the Venue FK during the occupancy-index
            // update. Take the same ordered Venue locks as acquisition writers.
            $this->reservations->lockVenues(array_column($preview['releases'], 'venue_id'));
            $currentActor = User::query()->lockForUpdate()->find($actor->id);
            $actorName = $this->actors->snapshot($currentActor);
            $now = CarbonImmutable::now('UTC');
            foreach ($preview['releases'] as $fixture) {
                if (CarbonImmutable::parse($fixture['date'], CategoryEntryWithdrawalService::SCHEDULE_TIMEZONE)->lte($now)) {
                    throw new InvalidArgumentException('La previsualización ha caducado. Vuelve a revisar la operación.');
                }
            }
            $recorded = $now->format('Y-m-d H:i:s.u');
            $operationId = (string) Str::uuid();
            $eventId = DB::table('category_archive_events')->insertGetId([
                'category_id' => $category->id,
                'action' => $action,
                'actor_user_id' => $currentActor->id,
                'actor_name_snapshot' => $actorName,
                'reason' => $reason,
                'confirmed_digest' => $digest,
                'operation_id' => $operationId,
                'recorded_at' => $recorded,
            ]);

            foreach ($preview['releases'] as $fixture) {
                $this->release($tx, $fixture, $eventId, $currentActor, $operationId);
            }

            if (DB::table('categories')->where('id', $category->id)->update([
                'archived_at' => $action === self::ARCHIVE ? $recorded : null,
            ]) !== 1) {
                throw new CompetitionScopeIntegrityException('archive_projection_write');
            }
        });
    }

    private function inspect(CompetitionTransactionContext $tx, Category $category, string $action): array
    {
        if (! in_array($action, [self::ARCHIVE, self::REACTIVATE], true)) {
            throw new InvalidArgumentException('La acción de archivo no es válida.');
        }

        // Match D07 and Copa's ancestor order. Category deletion serializes on the
        // category itself; season deletion must acquire this same Championship.
        $championship = Championship::query()->lockForUpdate()->findOrFail($category->championship_id);
        $lock = $this->locks->lockCategoryAndCurrentOfficialResults((int) $category->id);
        if ((int) $lock->category->championship_id !== (int) $championship->id) {
            throw new InvalidArgumentException('La categoría ha cambiado de campeonato. Vuelve a abrir la operación.');
        }

        $scope = CompetitionDestructionScope::category((int) $category->id);
        $evidence = $this->history->read($tx, $scope);
        $outcome = $this->protection->evaluate($tx, $evidence, $scope)->outcome;
        $matches = $this->locks->lockRoundsAndMatches([$category->id]);
        $rounds = $matches['rounds']->keyBy('id');
        $fixtures = $matches['matches'];
        $matchIds = $fixtures->modelKeys();
        $events = $this->historyFor($category);
        $archivedAt = $lock->category->getRawOriginal('archived_at');
        $this->assertHistoryOrder($events);

        // The container reader already locked these rows by primary key.
        // On this pinned RC root read their additional columns without a second
        // locking scan that could wait on an unrelated category.
        $read = fn (string $table, string $key, array $ids, array $columns) => DB::table($table)
            ->whereIn($key, $ids)->orderBy('id')->get($columns);
        $reports = $read('match_result_reports', 'game_match_id', $matchIds, ['id', 'game_match_id', 'status']);
        $requests = $read('match_reschedule_requests', 'game_match_id', $matchIds, ['id', 'game_match_id', 'status', 'requested_scheduled_date', 'requested_venue_id']);
        $revisions = $read('game_match_result_revisions', 'game_match_id', $matchIds, ['id', 'game_match_id', 'revision_digest']);
        $entries = $read('category_entries', 'category_id', [$category->id], ['id', 'status']);
        $withdrawals = $read('category_entry_withdrawals', 'category_entry_id', $entries->pluck('id')->all(), ['id', 'category_entry_id']);
        $causes = $read('category_entry_withdrawal_matches', 'game_match_id', $matchIds, ['id', 'game_match_id', 'withdrawal_id']);
        $cupWithdrawals = $read('cup_withdrawals', 'source_game_match_id', $matchIds, ['id', 'source_game_match_id']);
        $cupResolutions = $read('cup_withdrawal_resolutions', 'game_match_id', $matchIds, ['id', 'game_match_id']);
        // G0.4: closed incidents are protected history, not pending work.
        $incidents = $read('league_incident_resolutions', 'game_match_id', $matchIds, ['id', 'game_match_id', 'result_report_id', 'reschedule_request_id']);
        $closedReports = $incidents->pluck('result_report_id')->filter()->map(fn ($id) => (int) $id)->all();
        $closedRequests = $incidents->pluck('reschedule_request_id')->filter()->map(fn ($id) => (int) $id)->all();
        $officialMatches = DB::table('category_official_result_match_snapshots')->whereIn('source_game_match_id', $matchIds)
            ->orderBy('id')->get(['id', 'official_result_id', 'source_game_match_id']);
        $withdrawnEntryIds = $entries->where('status', 'withdrawn')->pluck('id')->merge($withdrawals->pluck('category_entry_id'));
        foreach ($fixtures->whereIn('id', $revisions->pluck('game_match_id')->unique()) as $revisionMatch) {
            $this->revisions->before($revisionMatch);
        }

        $blockers = [];
        $releases = [];
        if (($archivedAt !== null) === ($action === self::ARCHIVE)) {
            $blockers[] = $action === self::ARCHIVE ? 'La categoría ya está archivada.' : 'La categoría ya está en el listado activo.';
        }

        if ($action === self::ARCHIVE) {
            // A validated result already settles its immutable reports, whatever
            // their status or score. Any other fixture keeps them pending.
            $settledMatches = $fixtures->filter(fn (GameMatch $match) => $match->status === GameMatchStatus::VALIDATED)->modelKeys();
            if ($reports->whereIn('status', ['submitted', 'conflict'])->reject(fn ($row) => in_array((int) $row->id, $closedReports, true)
                    || in_array((int) $row->game_match_id, $settledMatches, true))->isNotEmpty()
                || $fixtures->contains(fn (GameMatch $match) => in_array($match->status, [GameMatchStatus::SUBMITTED, GameMatchStatus::UNDER_REVIEW], true))) {
                $blockers[] = 'Hay reportes pendientes o conflictos de resultado. Resuélvelos antes de archivar.';
            }
            if ($requests->where('status', 'submitted')->reject(fn ($row) => in_array((int) $row->id, $closedRequests, true))->isNotEmpty()) {
                $blockers[] = 'Hay solicitudes de reprogramación abiertas.';
            }

            $now = CarbonImmutable::now();
            foreach ($fixtures as $match) {
                $date = $match->getRawOriginal('scheduled_date');
                $scheduled = $date === null ? null : CarbonImmutable::parse($date, CategoryEntryWithdrawalService::SCHEDULE_TIMEZONE);
                if ($match->status !== GameMatchStatus::SCHEDULED || $scheduled === null || $scheduled->lte($now)) {
                    continue;
                }

                $round = $rounds[$match->round_id];
                $impact = $this->guard->classifyMatchImpact($round, $lock);
                try {
                    if ($impact !== null) {
                        $this->guard->assertOfficialAllows($lock, $impact);
                    }
                } catch (OfficialResultMutationBlockedException) {
                    $blockers[] = "La reserva del partido {$match->id} está protegida por un resultado oficial.";

                    continue;
                }

                if ($officialMatches->contains('source_game_match_id', $match->id) || $reports->contains('game_match_id', $match->id)
                    || $requests->contains('game_match_id', $match->id) || $revisions->contains('game_match_id', $match->id)
                    || $causes->contains('game_match_id', $match->id) || $withdrawnEntryIds->intersect([$match->home_entry_id, $match->away_entry_id])->isNotEmpty()
                    || $cupWithdrawals->contains('source_game_match_id', $match->id) || $cupResolutions->contains('game_match_id', $match->id)
                    || $incidents->contains('game_match_id', $match->id)
                    || collect([...GameMatchResultRevisionWriter::RESULT, ...GameMatchResultRevisionWriter::ACTORS])->contains(fn ($key) => $match->$key !== null)) {
                    $blockers[] = "La reserva del partido {$match->id} tiene historia protegida y no se puede liberar.";

                    continue;
                }

                $releases[] = [
                    'id' => (int) $match->id, 'status' => $match->status->value, 'date' => $date,
                    'venue_id' => $match->venue_id === null ? null : (int) $match->venue_id,
                    'occupies' => $this->occupancy->occupies($match->status, $match->venue_id, $scheduled),
                ];
            }
        }

        $preview = [
            'action' => $action,
            'releases' => $releases,
            'blockers' => $blockers,
            'deletable' => $outcome === CompetitiveHistoryOutcome::ALLOW_CORE,
            'history' => $events,
        ];
        $preview['digest'] = ResultRevisionCanonicalJson::digest([
            'version' => 1,
            'category_id' => (int) $category->id,
            'championship_id' => (int) $championship->id,
            'season_id' => (int) $championship->season_id,
            'projection' => $archivedAt,
            'category_state' => array_intersect_key($lock->category->getRawOriginal(),
                array_flip(['status', 'gender', 'age_group', 'level'])),
            'action' => $action,
            'events' => (array) $events->last(),
            'history_scope' => [$evidence->affected, $evidence->protected, $evidence->unresolved, $evidence->preparatory, $evidence->entityScopes],
            'fixtures' => $fixtures->map(fn (GameMatch $match): array => array_intersect_key($match->getRawOriginal(),
                array_flip(['id', 'round_id', 'home_entry_id', 'away_entry_id', 'scheduled_date', 'venue_id', 'status', ...GameMatchResultRevisionWriter::RESULT, ...GameMatchResultRevisionWriter::ACTORS])))->all(),
            'official_parts' => $lock->currentOfficialResults->pluck('source_digest', 'id')->all(),
            'revisions' => $revisions->pluck('revision_digest', 'id')->all(),
            'reports' => $reports->map(fn ($row) => (array) $row)->all(),
            'requests' => $requests->map(fn ($row) => (array) $row)->all(),
            'releases' => $releases,
            'blockers' => $blockers,
        ]);

        return $preview;
    }

    public function historyFor(Category $category): Collection
    {
        return DB::table('category_archive_events')->where('category_id', $category->id)->orderBy('id')->get();
    }

    private function assertHistoryOrder(Collection $events): void
    {
        $expected = self::ARCHIVE;
        foreach ($events as $event) {
            if ($event->action !== $expected) {
                throw new CompetitionScopeIntegrityException('archive_history_order');
            }
            $expected = $expected === self::ARCHIVE ? self::REACTIVATE : self::ARCHIVE;
        }
    }

    private function release(CompetitionTransactionContext $tx, array $fixture, int $eventId, User $actor, string $operationId): void
    {
        $match = new GameMatch;
        $match->id = $fixture['id'];
        $before = $this->revisions->state($match, lock: false);
        DB::table('category_archive_event_matches')->insert([
            'archive_event_id' => $eventId,
            'game_match_id' => $fixture['id'],
            'previous_status' => $fixture['status'],
            'previous_scheduled_date' => $fixture['date'],
            'previous_venue_id' => $fixture['venue_id'],
        ]);

        // The existing generated occupancy index releases the slot on status change.
        if (DB::table('game_matches')->where('id', $fixture['id'])->where('status', $fixture['status'])
            ->update(['status' => GameMatchStatus::POSTPONED->value]) !== 1) {
            throw new CompetitionScopeIntegrityException('archive_release_write');
        }
        $this->revisions->append($match, $before, 'admin_status_changed', $actor, [
            'archive_event_id' => $eventId,
            'calendar_before' => ['scheduled_date' => $fixture['date'], 'venue_id' => $fixture['venue_id']],
            'calendar_after' => ['scheduled_date' => $fixture['date'], 'venue_id' => $fixture['venue_id']],
        ], $operationId, archiveTransaction: $tx);
    }
}
