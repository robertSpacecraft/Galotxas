<?php

namespace App\Services\LeagueCompetition;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Models\User;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\ResultRevisionCanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LeagueProvenance
{
    private const WRITER = 'league-provenance-v1';

    public function __construct(private readonly OfficialResultActorSnapshotService $actors) {}

    /** Caller owns the current category, or has just inserted it in this transaction. */
    public function establish(int $category, int $championship, string $type, string $boundary, ?User $actor, array $observed = []): array
    {
        $this->require(DB::transactionLevel() > 0 && in_array($boundary, ['empty_instrumented', 'legacy_boundary'], true), 'genesis_boundary');
        $origin = $boundary === 'empty_instrumented' ? 'category_creation' : 'legacy_observation';
        $row = [
            'category_id' => $category, 'boundary_kind' => $boundary, 'boundary_origin' => $origin,
            'recorded_at' => $this->now(), 'writer_version' => self::WRITER,
            ...$this->actor($actor),
            ...$this->encode('genesis', [
                'schema' => 'league-genesis-v1', 'category_id' => $category, 'championship_id' => $championship,
                'modality' => $type, 'boundary_kind' => $boundary, 'boundary_origin' => $origin,
                'observed' => $observed,
            ]),
        ];
        $row['id'] = DB::table('league_category_geneses')->insertGetId($row);

        return $row;
    }

    /** Reads one category's immutable chain. Callers hold the category mutex for authority. */
    public function read(int $category, bool $lock = false): array
    {
        $genesis = $this->current(DB::table('league_category_geneses')->where('category_id', $category), $lock)
            ->first(['id', 'category_id', 'boundary_kind', 'boundary_origin', 'recorded_at', 'writer_version', 'genesis_payload', 'genesis_digest']);
        $chain = $this->current(DB::table('league_generation_manifests')->where('category_id', $category)->orderBy('generation_sequence'), $lock)
            ->get(['id', 'category_id', 'genesis_id', 'genesis_digest', 'generation_sequence', 'generation_run_id', 'provenance_type',
                'previous_generation_sequence', 'previous_manifest_digest', 'recorded_at', 'writer_version', 'manifest_payload', 'manifest_digest']);
        if ($genesis === null) {
            $this->require($chain->isEmpty(), 'manifest_without_genesis');

            return ['genesis' => null, 'manifests' => []];
        }

        $genesis = LeagueSnapshotProjection::normalize((array) $genesis, ['id' => 'int', 'category_id' => 'int']);
        $genesis['data'] = $this->decode($genesis, 'genesis');
        $this->require($genesis['writer_version'] === self::WRITER
            && ($genesis['data']['schema'] ?? null) === 'league-genesis-v1'
            && ($genesis['data']['category_id'] ?? null) === $category
            && ($genesis['data']['boundary_kind'] ?? null) === $genesis['boundary_kind']
            && ($genesis['data']['boundary_origin'] ?? null) === $genesis['boundary_origin']
            && is_int($genesis['data']['championship_id'] ?? null)
            && in_array($genesis['data']['modality'] ?? null, ['singles', 'doubles'], true)
            && is_array($genesis['data']['observed'] ?? null), 'genesis_coordinates');

        $rows = [];
        $previous = null;
        foreach ($chain as $record) {
            $row = LeagueSnapshotProjection::normalize((array) $record, [
                'id' => 'int', 'category_id' => 'int', 'genesis_id' => 'int', 'generation_sequence' => 'int', 'previous_generation_sequence' => '?int',
            ]);
            $row['data'] = $this->decode($row, 'manifest');
            $sequence = count($rows) + 1;
            $this->require($row['writer_version'] === self::WRITER
                && $row['provenance_type'] === 'instrumented_generation'
                && $row['genesis_id'] === $genesis['id'] && $row['genesis_digest'] === $genesis['genesis_digest']
                && $row['generation_sequence'] === $sequence
                && $row['previous_generation_sequence'] === ($previous['generation_sequence'] ?? null)
                && $row['previous_manifest_digest'] === ($previous['manifest_digest'] ?? null), 'manifest_chain');
            $this->verifyManifest($row, $genesis);
            $previous = $row;
            $rows[] = $row;
        }

        return ['genesis' => $genesis, 'manifests' => $rows];
    }

    public function append(array $genesis, ?array $previous, string $run, array $categories, array $structure, ?User $actor): void
    {
        $this->require(DB::transactionLevel() > 0, 'manifest_transaction');
        $sequence = ($previous['generation_sequence'] ?? 0) + 1;
        DB::table('league_generation_manifests')->insert([
            'category_id' => $genesis['category_id'], 'genesis_id' => $genesis['id'], 'genesis_digest' => $genesis['genesis_digest'],
            'generation_sequence' => $sequence, 'generation_run_id' => $run, 'provenance_type' => 'instrumented_generation',
            'previous_generation_sequence' => $previous['generation_sequence'] ?? null,
            'previous_manifest_digest' => $previous['manifest_digest'] ?? null,
            'recorded_at' => $this->now(), 'writer_version' => self::WRITER, ...$this->actor($actor),
            ...$this->encode('manifest', [
                'schema' => 'league-generation-v1', 'category_id' => $genesis['category_id'],
                'championship_id' => $genesis['data']['championship_id'], 'modality' => $structure['modality'],
                'genesis_id' => $genesis['id'], 'genesis_digest' => $genesis['genesis_digest'],
                'generation_sequence' => $sequence, 'generation_run_id' => $run,
                'provenance_type' => 'instrumented_generation', 'generator_version' => 'round-robin-v1',
                'affected_categories' => $categories,
                ...$structure,
            ]),
        ]);
    }

    public function structure(int $category, string $modality, array $entryIds, array $roundIds): array
    {
        $entries = collect(LeagueSnapshotProjection::rows(
            DB::table('category_entries')->where('category_id', $category)->whereIntegerInRaw('id', $entryIds),
            ['entry_type' => 'string', 'player_id' => '?int', 'team_id' => '?int'], false,
        ))->map(fn (array $entry) => (object) $entry);
        $teams = DB::table('teams')->where('category_id', $category)->whereIntegerInRaw('id', $entries->pluck('team_id')->filter()->all())
            ->pluck('id')->all();
        $members = DB::table('team_members')->whereIntegerInRaw('team_id', $teams)->orderBy('player_id')
            ->get(['team_id', 'player_id', 'role_in_team'])->map(fn ($row) => (object) LeagueSnapshotProjection::normalize((array) $row,
                ['team_id' => 'int', 'player_id' => 'int', 'role_in_team' => '?string']))->groupBy('team_id');
        $cohort = $entries->map(function ($entry) use ($members, $modality): array {
            $people = $members->get($entry->team_id, collect())->map(
                fn ($member) => ['player_id' => $member->player_id, 'role' => $member->role_in_team]
            )->all();
            $roles = array_column($people, 'role');
            sort($roles);
            $this->require($modality === 'singles'
                ? $entry->entry_type === 'player' && $entry->player_id !== null && $entry->team_id === null
                : $entry->entry_type === 'team' && $entry->player_id === null && $entry->team_id !== null && $roles === ['back', 'front'],
                'manifest_entry_identity');

            return [...(array) $entry, 'members' => $people];
        })->all();
        $rounds = LeagueSnapshotProjection::rows(DB::table('rounds')->where('category_id', $category)->whereIntegerInRaw('id', $roundIds),
            ['order' => 'int', 'type' => 'string', 'phase' => '?string', 'stage' => '?string'], false);
        $fixtures = LeagueSnapshotProjection::rows(DB::table('game_matches')->whereIntegerInRaw('round_id', $roundIds),
            ['round_id' => 'int', 'home_entry_id' => 'int', 'away_entry_id' => 'int'], false);
        $this->require(array_column($cohort, 'id') === $entryIds && array_column($rounds, 'id') === $roundIds, 'manifest_structure');

        return compact('modality', 'cohort', 'rounds', 'fixtures');
    }

    /**
     * Resolve membership from recorded coordinates, before assigning a revision to a generation.
     * Archived writers already hold the same category mutex and can use their pinned RC read.
     */
    public function membership(int $category, array $state, bool $lock): ?array
    {
        // The sport writers also serve legacy Copa and Liga fixtures.
        $round = $this->current(DB::table('rounds')->where('id', $state['round_id']), $lock)->first(['id', 'type', 'phase', 'stage', 'order']);
        if ($round?->type === 'cup' && $round->phase === 'cup' && in_array($round->stage, ['semifinal', 'final', 'third_place'], true)) {
            return null;
        }
        $chain = $this->read($category, $lock);
        $current = $chain['manifests'][array_key_last($chain['manifests'])] ?? null;
        if ($current === null) {
            return null;
        }
        $fixture = collect($current['data']['fixtures'])->firstWhere('id', $state['game_match_id']);
        $recordedRound = collect($current['data']['rounds'])->firstWhere('id', $state['round_id']);
        $this->require($fixture !== null && $round !== null && $recordedRound !== null
            && ResultRevisionCanonicalJson::encode($recordedRound) === ResultRevisionCanonicalJson::encode((array) $round)
            && $fixture['round_id'] === $state['round_id']
            && $fixture['home_entry_id'] === $state['home_entry_id']
            && $fixture['away_entry_id'] === $state['away_entry_id'], 'manifest_fixture_membership');

        return $current;
    }

    public function assertCurrentStructure(int $category, array $manifest, string $modality, array $roundIds): void
    {
        $data = $manifest['data'];
        $live = $this->structure($category, $modality, array_column($data['cohort'], 'id'), $roundIds);
        foreach (['modality', 'cohort', 'rounds', 'fixtures'] as $field) {
            $this->require(ResultRevisionCanonicalJson::encode($live[$field]) === ResultRevisionCanonicalJson::encode($data[$field]), 'manifest_live_'.$field);
        }
    }

    public function assertRun(array $manifest): void
    {
        $rows = DB::table('league_generation_manifests')->where('generation_run_id', $manifest['generation_run_id'])
            ->orderBy('category_id')->get(['category_id', 'manifest_payload', 'manifest_digest']);
        $this->require($rows->pluck('category_id')->map(fn ($id) => (int) $id)->all() === $manifest['data']['affected_categories'], 'manifest_run_categories');
        foreach ($rows as $record) {
            $data = $this->decode((array) $record, 'manifest');
            $this->require($data['affected_categories'] === $manifest['data']['affected_categories']
                && $data['championship_id'] === $manifest['data']['championship_id']
                && $data['category_id'] === (int) $record->category_id
                && $data['generation_run_id'] === $manifest['generation_run_id'], 'manifest_run_identity');
        }
    }

    private function verifyManifest(array $row, array $genesis): void
    {
        $data = $row['data'];
        $this->require(($data['schema'] ?? null) === 'league-generation-v1'
            && ($data['championship_id'] ?? null) === $genesis['data']['championship_id']
            && ($data['generator_version'] ?? null) === 'round-robin-v1'
            && in_array($data['modality'] ?? null, ['singles', 'doubles'], true), 'manifest_schema');
        foreach (['category_id', 'genesis_id', 'genesis_digest', 'generation_sequence', 'generation_run_id', 'provenance_type'] as $field) {
            $this->require(($data[$field] ?? null) === $row[$field], 'manifest_'.$field);
        }

        $ids = $data['affected_categories'] ?? null;
        $this->require(is_array($ids) && array_is_list($ids), 'manifest_affected_categories');
        $this->assertOrder($ids);
        $this->require(in_array($row['category_id'], $ids, true), 'manifest_category_set');
        foreach (['cohort', 'rounds', 'fixtures'] as $field) {
            $list = $data[$field] ?? null;
            $this->require(is_array($list) && array_is_list($list) && $list !== []
                && collect($list)->every(fn ($item) => is_array($item) && isset($item['id'])), 'manifest_'.$field.'_list');
            $this->assertOrder(array_column($list, 'id'));
        }
        foreach ($data['rounds'] as $round) {
            $this->require(($round['type'] ?? null) === 'league' && ($round['phase'] ?? null) === 'league'
                && ($round['stage'] ?? null) === 'matchday' && is_int($round['order'] ?? null), 'manifest_round');
        }
        foreach ($data['cohort'] as $entry) {
            $members = $entry['members'] ?? null;
            $this->require(is_array($members) && array_is_list($members), 'manifest_members');
            $memberIds = array_column($members, 'player_id');
            $this->assertOrder($memberIds);
            $roles = array_column($members, 'role');
            sort($roles);
            $this->require($data['modality'] === 'singles'
                ? ($entry['entry_type'] ?? null) === 'player' && is_int($entry['player_id'] ?? null)
                    && array_key_exists('team_id', $entry) && $entry['team_id'] === null && $members === []
                : ($entry['entry_type'] ?? null) === 'team' && is_int($entry['team_id'] ?? null)
                    && array_key_exists('player_id', $entry) && $entry['player_id'] === null && $roles === ['back', 'front']
                    && count($memberIds) === 2, 'manifest_cohort_identity');
        }
        $rounds = array_column($data['rounds'], 'id');
        $entries = array_column($data['cohort'], 'id');
        foreach ($data['fixtures'] as $fixture) {
            $this->require(in_array($fixture['round_id'] ?? null, $rounds, true)
                && in_array($fixture['home_entry_id'] ?? null, $entries, true)
                && in_array($fixture['away_entry_id'] ?? null, $entries, true)
                && $fixture['home_entry_id'] !== $fixture['away_entry_id'], 'manifest_fixture');
        }
    }

    private function assertOrder(array $ids): void
    {
        $previous = 0;
        foreach ($ids as $id) {
            $this->require(is_int($id) && $id > $previous, 'manifest_order');
            $previous = $id;
        }
    }

    public function encode(string $prefix, array $data): array
    {
        $payload = ResultRevisionCanonicalJson::encode($data);

        return [$prefix.'_payload' => $payload, $prefix.'_digest' => hash('sha256', $payload)];
    }

    public function decode(array $row, string $prefix): array
    {
        $bytes = $row[$prefix.'_payload'];
        try {
            $data = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            $this->require(is_array($data) && ResultRevisionCanonicalJson::encode($data) === $bytes
                && hash_equals($row[$prefix.'_digest'], hash('sha256', $bytes)), $prefix.'_digest');
        } catch (\JsonException|\InvalidArgumentException) {
            throw new CompetitionScopeIntegrityException($prefix.'_payload');
        }

        return $data;
    }

    public function actor(?User $actor): array
    {
        return $actor === null
            ? ['actor_kind' => 'system', 'actor_source_user_id' => null, 'actor_name_snapshot' => null, 'actor_system_key' => 'galotxas.league']
            : ['actor_kind' => 'user', 'actor_source_user_id' => $actor->id, 'actor_name_snapshot' => $this->actors->snapshot($actor), 'actor_system_key' => null];
    }

    public function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }

    private function current(Builder $query, bool $lock): Builder
    {
        return $lock ? $query->lockForUpdate() : $query;
    }

    private function require(bool $valid, string $code): void
    {
        if (! $valid) {
            throw new CompetitionScopeIntegrityException($code);
        }
    }
}
