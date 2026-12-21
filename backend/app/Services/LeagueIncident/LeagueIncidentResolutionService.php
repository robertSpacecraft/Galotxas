<?php

namespace App\Services\LeagueIncident;

use App\Exceptions\LeagueIncidentResolutionException;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CompetitionWithdrawalGuard;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\LeagueCompetition\LeagueSnapshotProjection;
use App\Services\MatchParticipantTransaction;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Administrative, audited closure of a League incident without a sporting
 * outcome: a pending reschedule request, or orphan result reports on a fixture
 * that has no live result. Evidence rows are never changed or deleted. The
 * closure neither proves that a fixture was not played nor creates a result.
 */
final class LeagueIncidentResolutionService
{
    public const PREVIEW_SCHEMA = 'league-incident-preview-v1';

    public const BLOCKERS = [
        'not_league_fixture' => 'El partido no pertenece a la Liga de la categoría.',
        'archived_category' => 'La categoría está archivada.',
        'official_result' => 'La Liga tiene un resultado oficial vigente. Reábrelo antes de resolver incidencias.',
        'withdrawal_protected' => 'Una retirada protege este partido y su historial.',
        'inconsistent_resolution' => 'Las resoluciones existentes no coinciden con la evidencia del partido.',
        'ordinary_result_route' => 'El partido tiene un resultado pendiente o en revisión: usa la resolución ordinaria de resultados.',
        'reports_resolved_by_result' => 'El resultado validado ya resuelve los reportes del partido.',
        'inconsistent_match_state' => 'El partido conserva datos de resultado incompatibles con una incidencia sin resultado.',
        'no_open_evidence' => 'No hay evidencia abierta de este tipo en el partido.',
    ];

    public function __construct(
        private readonly CompetitionWithdrawalGuard $guard,
        private readonly GameMatchResultRevisionWriter $revisions,
        private readonly MatchParticipantTransaction $transaction,
        private readonly OfficialResultActorSnapshotService $actors,
    ) {}

    /** Read-only. The digest binds the facts and the complete open set. */
    public function preview(int $categoryId, int $matchId, string $type): array
    {
        $this->require(in_array($type, LeagueIncidentEvidence::TYPES, true), 'El tipo de incidencia no es válido.');

        return DB::transaction(fn (): array => $this->analyse($this->state($categoryId, $matchId, false), $type));
    }

    /**
     * Round-trip the complete open set; this is no per-row selection. An exact
     * retry of a committed operation returns its rows without writing.
     *
     * @param  list<int>  $evidenceIds
     * @return list<array<string, mixed>>
     */
    public function resolve(int $categoryId, int $matchId, string $type, User $actor, string $reason, string $expectedDigest, array $evidenceIds): array
    {
        $this->require(in_array($type, LeagueIncidentEvidence::TYPES, true), 'El tipo de incidencia no es válido.');
        $reason = trim($reason);
        $this->require($reason !== '' && preg_match('/[^\s]/u', $reason) === 1 && mb_strlen($reason) <= 2000, 'El motivo de la resolución es obligatorio y admite hasta 2.000 caracteres.');
        $this->require(preg_match('/^[a-f0-9]{64}$/D', $expectedDigest) === 1, 'La huella de previsualización no es válida.');
        $this->require(array_is_list($evidenceIds) && $evidenceIds !== [] && count(array_unique($evidenceIds, SORT_REGULAR)) === count($evidenceIds)
            && collect($evidenceIds)->every(fn ($id): bool => is_int($id) && $id > 0), 'La evidencia confirmada no es válida.');
        sort($evidenceIds, SORT_NUMERIC);

        return $this->transaction->run(function () use ($categoryId, $matchId, $type, $actor, $reason, $expectedDigest, $evidenceIds): array {
            $match = new GameMatch;
            $match->setRawAttributes(['id' => $matchId]);
            // Category → official → round → match → entries/withdrawal evidence.
            $locked = $this->guard->lockAndGuardMatch($match);
            if ((int) $locked->round->category_id !== $categoryId) {
                throw (new ModelNotFoundException)->setModel(GameMatch::class, [$matchId]);
            }
            // Reports and the revision chain, then requests and resolutions.
            $before = $this->revisions->before($locked);
            $state = $this->state($categoryId, $matchId, true);

            $column = $type === LeagueIncidentEvidence::REPORT ? 'result_report_id' : 'reschedule_request_id';
            $existing = collect($state['resolutions'])->whereIn($column, $evidenceIds);
            if ($existing->isNotEmpty()) {
                $operation = $existing->pluck('operation_id')->unique();
                $stored = DB::table('league_incident_resolutions')->where('operation_id', $operation->first())->orderBy('id')->lockForUpdate()->get();
                $this->require($operation->count() === 1 && $existing->count() === count($evidenceIds)
                    && $stored->count() === count($evidenceIds)
                    && $stored->every(fn ($row): bool => (int) $row->actor_user_id === (int) $actor->id && $row->reason === $reason
                        && $row->evidence_type === $type && (int) $row->game_match_id === $matchId),
                    'La evidencia ya fue resuelta por otra operación.');

                return $stored->map(fn ($row): array => (array) $row)->all();
            }

            $preview = $this->analyse($state, $type);
            $this->require(hash_equals($preview['digest'], $expectedDigest), 'La previsualización ha caducado; vuelve a previsualizar.');
            $this->require($preview['eligible'], 'La incidencia no puede resolverse en el estado actual del partido.');
            $this->require($preview['open_ids'] === $evidenceIds, 'La confirmación debe devolver el conjunto completo de evidencia abierta.');

            $current = User::query()->whereKey($actor->id)->lockForUpdate()->first();
            $name = $this->actors->snapshot($current);
            $head = $this->revisions->head($locked, $before);
            $operationId = (string) Str::uuid();
            $resolvedAt = CarbonImmutable::now()->format('Y-m-d H:i:s.u');
            $rows = [];
            foreach ($preview['evidence'] as $row) {
                $payload = Json::encode(LeagueIncidentEvidence::payload($type, $row));
                $values = [
                    'operation_id' => $operationId, 'category_id' => $categoryId, 'game_match_id' => $matchId,
                    'evidence_type' => $type,
                    'result_report_id' => $type === LeagueIncidentEvidence::REPORT ? $row['id'] : null,
                    'reschedule_request_id' => $type === LeagueIncidentEvidence::REQUEST ? $row['id'] : null,
                    'revision_sequence' => $head === null ? 0 : (int) $head['revision_sequence'],
                    'revision_digest' => $head['revision_digest'] ?? null,
                    'evidence_payload' => $payload, 'evidence_digest' => hash('sha256', $payload),
                    'actor_user_id' => (int) $current->id, 'actor_name_snapshot' => $name,
                    'reason' => $reason, 'resolved_at' => $resolvedAt,
                ];
                $values['id'] = DB::table('league_incident_resolutions')->insertGetId($values);
                $rows[] = $values;
            }

            return $rows;
        });
    }

    private function analyse(array $state, string $type): array
    {
        $match = $state['match'];
        $blockers = [];
        $round = $state['round'];
        if ($round['type'] !== 'league' || ! in_array($round['phase'], [null, 'league'], true)) {
            $blockers[] = 'not_league_fixture';
        }
        if ($state['category']['archived_at'] !== null) {
            $blockers[] = 'archived_category';
        }
        if (collect($state['official'])->contains(fn (array $row): bool => $row['status'] === 'official' && $row['competition_part'] === 'league')) {
            $blockers[] = 'official_result';
        }
        if (collect($state['entries'])->contains('status', 'withdrawn') || $state['withdrawals'] !== [] || $state['withdrawal_matches'] !== []) {
            $blockers[] = 'withdrawal_protected';
        }
        $coverage = LeagueIncidentEvidence::coverage($state['category']['id'], $match['id'], $state['reports'], $state['requests'],
            $state['resolutions'], $state['revisions']);
        if ($coverage['inconsistent']) {
            $blockers[] = 'inconsistent_resolution';
        }
        if ($type === LeagueIncidentEvidence::REPORT) {
            $open = array_values(array_filter($state['reports'], fn (array $row): bool => ! in_array($row['id'], $coverage['report_ids'], true)));
            if (in_array($match['status'], ['submitted', 'under_review'], true)) {
                $blockers[] = 'ordinary_result_route';
            } elseif ($match['status'] === 'validated') {
                $blockers[] = 'reports_resolved_by_result';
            } elseif (! in_array($match['status'], ['scheduled', 'postponed', 'cancelled'], true)
                || collect(['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'])->contains(fn (string $field): bool => $match[$field] !== null)) {
                $blockers[] = 'inconsistent_match_state';
            }
        } else {
            // A validated pair is history; only a pending request is an incident,
            // whatever the result of the fixture (a validated result is kept).
            $open = array_values(array_filter($state['requests'], fn (array $row): bool => $row['status'] === 'submitted'
                && ! in_array($row['id'], $coverage['request_ids'], true)));
        }
        if ($open === []) {
            $blockers[] = 'no_open_evidence';
        }
        $blockers = array_values(array_unique($blockers));
        $summary = [
            'category_id' => $state['category']['id'], 'match_id' => $match['id'], 'type' => $type,
            'match' => $match, 'evidence' => $open, 'open_ids' => array_column($open, 'id'),
            'covered' => $type === LeagueIncidentEvidence::REPORT ? $coverage['report_ids'] : $coverage['request_ids'],
            'blockers' => $blockers, 'eligible' => $blockers === [],
        ];
        $summary['digest'] = Json::digest(['schema' => self::PREVIEW_SCHEMA, 'state' => $state, 'decision' => $summary]);

        return $summary;
    }

    private function state(int $categoryId, int $matchId, bool $lock): array
    {
        $read = fn (Builder $query, array $shape): array => LeagueSnapshotProjection::rows($query, $shape, $lock);
        $matches = $read(DB::table('game_matches')->where('id', $matchId), LeagueSnapshotProjection::shape('matches'));
        if ($matches === []) {
            throw (new ModelNotFoundException)->setModel(GameMatch::class, [$matchId]);
        }
        $match = $matches[0];
        $round = $read(DB::table('rounds')->where('id', $match['round_id']), ['category_id' => 'int', 'type' => 'string', 'phase' => '?string', 'stage' => '?string'])[0];
        if ($round['category_id'] !== $categoryId) {
            throw (new ModelNotFoundException)->setModel(GameMatch::class, [$matchId]);
        }
        $category = $read(DB::table('categories')->where('id', $categoryId), ['archived_at' => '?string'])[0];
        $official = $read(DB::table('category_official_results')->where('category_id', $categoryId), ['competition_part' => 'string', 'status' => 'string', 'version' => 'int']);
        $entryIds = array_values(array_filter([$match['home_entry_id'], $match['away_entry_id']]));
        $entries = $read(DB::table('category_entries')->whereIn('id', $entryIds), ['status' => 'string']);
        $withdrawals = $read(DB::table('category_entry_withdrawals')->whereIn('category_entry_id', $entryIds), ['category_entry_id' => 'int']);
        $causes = $read(DB::table('category_entry_withdrawal_matches')->where('game_match_id', $matchId), ['withdrawal_id' => 'int', 'action' => 'string']);
        $reports = $read(DB::table('match_result_reports')->where('game_match_id', $matchId), LeagueSnapshotProjection::shape('reports'));
        $requests = $read(DB::table('match_reschedule_requests')->where('game_match_id', $matchId), LeagueSnapshotProjection::shape('requests'));
        $resolutions = $read(DB::table('league_incident_resolutions')->where(fn (Builder $query) => $query->where('game_match_id', $matchId)
            ->orWhereIn('result_report_id', array_column($reports, 'id'))->orWhereIn('reschedule_request_id', array_column($requests, 'id'))),
            LeagueIncidentEvidence::ROW);
        $head = DB::table('game_match_result_revisions')->where('game_match_id', $matchId)->orderByDesc('revision_sequence')->first(['revision_sequence', 'revision_digest']);
        // G0.5b-FIX M01: the journal the existing anchors are verified against.
        $revisions = $read(DB::table('game_match_result_revisions')->where('game_match_id', $matchId), [
            'category_id' => 'int', 'game_match_id' => 'int', 'revision_sequence' => 'int', 'revision_digest' => 'string', 'recorded_at' => 'string',
        ]);

        return [
            'category' => ['id' => $categoryId] + $category, 'round' => ['id' => $match['round_id']] + $round, 'match' => $match,
            'official' => $official, 'entries' => $entries, 'withdrawals' => $withdrawals, 'withdrawal_matches' => $causes,
            'reports' => $reports, 'requests' => $requests, 'resolutions' => $resolutions, 'revisions' => $revisions,
            'revision_head' => $head === null ? null : ['sequence' => (int) $head->revision_sequence, 'digest' => $head->revision_digest],
        ];
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new LeagueIncidentResolutionException($message);
        }
    }
}
