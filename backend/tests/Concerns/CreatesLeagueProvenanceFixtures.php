<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Synthetic SQL fixtures only; no operational provenance writer. */
trait CreatesLeagueProvenanceFixtures
{
    protected function provenanceActor(): array
    {
        return [
            'writer_version' => 'sql-test-v1',
            'actor_kind' => 'system',
            'actor_source_user_id' => null,
            'actor_name_snapshot' => null,
            'actor_system_key' => 'isolated-sql-test',
        ];
    }

    protected function genesis(?Category $category = null, array $attributes = []): array
    {
        $row = array_replace([
            'category_id' => ($category ?? Category::factory()->create())->id,
            'boundary_kind' => 'empty_instrumented',
            'boundary_origin' => 'category_creation',
            'recorded_at' => '2026-11-14 09:00:00.123456',
            ...$this->provenanceActor(),
            'genesis_payload' => '{"schema":"synthetic-genesis"}',
            'genesis_digest' => hash('sha256', '{"schema":"synthetic-genesis"}'),
        ], $attributes);
        $row['id'] = DB::table('league_category_geneses')->insertGetId($row);

        return $row;
    }

    protected function manifest(array $genesis, array $attributes = []): array
    {
        $row = array_replace([
            'category_id' => $genesis['category_id'],
            'genesis_id' => $genesis['id'],
            'genesis_digest' => $genesis['genesis_digest'],
            'generation_sequence' => 1,
            'generation_run_id' => (string) Str::uuid(),
            'provenance_type' => 'instrumented_generation',
            'previous_generation_sequence' => null,
            'previous_manifest_digest' => null,
            'recorded_at' => '2026-11-14 09:01:00.234567',
            ...$this->provenanceActor(),
            'manifest_payload' => '{"schema":"synthetic-manifest"}',
            'manifest_digest' => hash('sha256', '{"schema":"synthetic-manifest"}'),
        ], $attributes);
        $row['id'] = DB::table('league_generation_manifests')->insertGetId($row);

        return $row;
    }

    protected function observation(array $genesis, ?array $manifest = null, array $attributes = []): array
    {
        if (! isset($attributes['withdrawal_id'])) {
            $entry = CategoryEntry::factory()->playerEntry()->create(['category_id' => $genesis['category_id']]);
            $attributes['withdrawal_id'] = DB::table('category_entry_withdrawals')->insertGetId([
                'category_entry_id' => $entry->id,
                'actor_user_id' => User::factory()->admin()->create()->id,
                'affected_player_id' => null,
                'reason' => 'Fixture SQL aislada.',
                'confirmed_digest' => hash('sha256', 'legacy-preview'),
                'withdrawn_at' => '2026-11-14 09:02:00',
            ]);
        }
        $row = array_replace([
            'category_id' => $genesis['category_id'],
            'genesis_id' => $genesis['id'],
            'genesis_digest' => $genesis['genesis_digest'],
            'generation_context' => $manifest ? 'manifested_generation' : 'before_first_generation',
            'manifest_id' => $manifest['id'] ?? null,
            'manifest_digest' => $manifest['manifest_digest'] ?? null,
            'observation_origin' => 'withdrawal_confirmation',
            'confirmation_version' => 3,
            'observed_at' => '2026-11-14 09:02:00.345678',
            ...$this->provenanceActor(),
            'observation_payload' => '{"schema":"synthetic-observation"}',
            'observation_digest' => hash('sha256', '{"schema":"synthetic-observation"}'),
        ], $attributes);
        $row['id'] = DB::table('category_entry_withdrawal_observations')->insertGetId($row);

        return $row;
    }

    protected function assertSqlRejected(int $code, callable $operation): void
    {
        try {
            DB::transaction($operation);
            $this->fail('MariaDB debía rechazar la operación SQL con '.$code);
        } catch (QueryException $exception) {
            $this->assertSame($code, (int) $exception->errorInfo[1], $exception->getMessage());
        }
    }

    protected function provenanceSnapshot(): array
    {
        $snapshot = [];
        foreach (DB::getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            $rows = DB::table($table)->get()->map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows);
            $snapshot[$table] = $rows;
        }
        ksort($snapshot);

        return $snapshot;
    }
}
