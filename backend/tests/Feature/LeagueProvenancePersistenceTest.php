<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryRegistration;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\Season;
use App\Models\Team;
use App\Models\User;
use App\Support\Migrations\LeagueProvenanceMigration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\TestCase;

class LeagueProvenancePersistenceTest extends TestCase
{
    use CreatesLeagueProvenanceFixtures;
    use RefreshDatabase;

    public function test_effective_schema_is_exact_and_all_fk_actions_and_column_order_are_verified(): void
    {
        $this->assertStringStartsWith('11.4.', DB::selectOne('SELECT VERSION() AS v')->v);
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            LeagueProvenanceMigration::verifyTable(DB::connection()->getPdo(), $table);
            $this->assertSame(0, DB::table($table)->count());
            $this->assertSame(LeagueProvenanceMigration::SQL_SHA256[$table], hash('sha256', LeagueProvenanceMigration::sql($table)));
            $this->assertSame(LeagueProvenanceMigration::EFFECTIVE_SQL_SHA256[$table], hash_file('sha256', database_path('schema/league-provenance/'.$table.'.effective.sql')));
        }
        $rules = DB::select("SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME REGEXP '^fk_(lcg|lgm|cewo)_' ORDER BY CONSTRAINT_NAME");
        $this->assertCount(8, $rules);
        foreach ($rules as $rule) {
            $this->assertSame($rule->CONSTRAINT_NAME === 'fk_lcg_category' ? 'CASCADE' : 'RESTRICT', $rule->DELETE_RULE);
            $this->assertSame('RESTRICT', $rule->UPDATE_RULE);
        }
        $keys = collect(DB::select("SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN ('fk_lgm_previous','fk_lgm_genesis','fk_cewo_genesis','fk_cewo_manifest') ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION"))->groupBy('CONSTRAINT_NAME');
        foreach ([
            'fk_lgm_previous' => [['category_id', 'previous_generation_sequence', 'previous_manifest_digest'], ['category_id', 'generation_sequence', 'manifest_digest']],
            'fk_lgm_genesis' => [['genesis_id', 'category_id', 'genesis_digest'], ['id', 'category_id', 'genesis_digest']],
            'fk_cewo_genesis' => [['genesis_id', 'category_id', 'genesis_digest'], ['id', 'category_id', 'genesis_digest']],
            'fk_cewo_manifest' => [['manifest_id', 'category_id', 'manifest_digest'], ['id', 'category_id', 'manifest_digest']],
        ] as $key => [$columns, $references]) {
            $this->assertSame($columns, $keys[$key]->pluck('COLUMN_NAME')->all());
            $this->assertSame($references, $keys[$key]->pluck('REFERENCED_COLUMN_NAME')->all());
        }
    }

    #[DataProvider('invalidActors')]
    public function test_each_table_rejects_invalid_actor_shapes_and_binary_literals(string $table, array $actor): void
    {
        $this->assertSqlRejected(4025, fn () => $this->insertFor($table, $actor));
    }

    public static function invalidActors(): array
    {
        $cases = [];
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            foreach ([
                'unknown' => ['actor_kind' => 'unknown'],
                'uppercase discriminator' => ['actor_kind' => 'SYSTEM'],
                'missing system key' => ['actor_system_key' => null],
                'uppercase system key' => ['actor_system_key' => 'League-Generator'],
                'blank system key' => ['actor_system_key' => ' '],
                'system with user id' => ['actor_source_user_id' => 7],
                'system with name' => ['actor_name_snapshot' => 'Sistema'],
                'user without id/name' => ['actor_kind' => 'user', 'actor_system_key' => null],
                'user id zero' => ['actor_kind' => 'user', 'actor_source_user_id' => 0, 'actor_name_snapshot' => 'Admin', 'actor_system_key' => null],
                'user blank name' => ['actor_kind' => 'user', 'actor_source_user_id' => 7, 'actor_name_snapshot' => " \t ", 'actor_system_key' => null],
                'user mixed key' => ['actor_kind' => 'user', 'actor_source_user_id' => 7, 'actor_name_snapshot' => 'Admin'],
            ] as $label => $actor) {
                $cases[$table.' '.$label] = [$table, $actor];
            }
        }

        return $cases;
    }

    public function test_actor_snapshots_survive_live_account_deletion_without_a_new_user_fk(): void
    {
        $user = User::factory()->create();
        $actor = ['actor_kind' => 'user', 'actor_source_user_id' => $user->id, 'actor_name_snapshot' => 'Administració històrica', 'actor_system_key' => null];
        $genesis = $this->genesis(attributes: $actor);
        $manifest = $this->manifest($genesis, $actor);
        $observation = $this->observation($genesis, $manifest, $actor);
        $user->delete();
        foreach (array_combine(LeagueProvenanceMigration::TABLES, [$genesis, $manifest, $observation]) as $table => $row) {
            $stored = (array) DB::table($table)->find($row['id']);
            foreach ($actor as $column => $value) {
                $this->assertEquals($value, $stored[$column]);
            }
        }
    }

    #[DataProvider('invalidPayloads')]
    public function test_payload_json_hashes_writer_and_binary_discriminants_are_checked(string $table, array $attributes, int $code): void
    {
        $this->assertSqlRejected($code, fn () => $this->insertFor($table, $attributes));
    }

    public static function invalidPayloads(): array
    {
        $cases = [];
        foreach (['league_category_geneses' => 'genesis', 'league_generation_manifests' => 'manifest', 'category_entry_withdrawal_observations' => 'observation'] as $table => $prefix) {
            foreach ([
                'invalid json' => [$prefix.'_payload' => '{broken'],
                'short digest' => [$prefix.'_digest' => str_repeat('a', 63)],
                'uppercase digest' => [$prefix.'_digest' => str_repeat('A', 64)],
                'nonhex digest' => [$prefix.'_digest' => str_repeat('g', 64)],
                'blank writer' => ['writer_version' => " \t "],
            ] as $label => $attributes) {
                $cases[$table.' '.$label] = [$table, $attributes, 4025];
            }
        }
        $cases['boundary mismatch'] = ['league_category_geneses', ['boundary_origin' => 'legacy_observation'], 4025];
        $cases['boundary uppercase'] = ['league_category_geneses', ['boundary_kind' => 'EMPTY_INSTRUMENTED'], 4025];
        $cases['provenance uppercase'] = ['league_generation_manifests', ['provenance_type' => 'INSTRUMENTED_GENERATION'], 4025];

        return $cases;
    }

    public function test_unicode_escaped_and_large_payload_bytes_and_microseconds_survive_exactly(): void
    {
        $payload = json_encode(['identity' => 'Pilota — Alacant / 日本語', 'escaped' => "\"\\\n", 'large' => str_repeat('à', 50_000)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $genesis = $this->genesis(attributes: ['genesis_payload' => $payload, 'genesis_digest' => hash('sha256', $payload)]);
        $manifest = $this->manifest($genesis, ['manifest_payload' => $payload, 'manifest_digest' => hash('sha256', $payload)]);
        $observation = $this->observation($genesis, $manifest, ['observation_payload' => $payload, 'observation_digest' => hash('sha256', $payload)]);
        foreach (array_combine(LeagueProvenanceMigration::TABLES, [[$genesis, 'genesis'], [$manifest, 'manifest'], [$observation, 'observation']]) as $table => [$row, $prefix]) {
            $stored = (array) DB::table($table)->find($row['id']);
            $this->assertSame($payload, $stored[$prefix.'_payload']);
            $this->assertSame(hash('sha256', $payload), $stored[$prefix.'_digest']);
            $time = $prefix === 'observation' ? 'observed_at' : 'recorded_at';
            $this->assertSame($row[$time], $stored[$time]);
        }
    }

    #[DataProvider('invalidChains')]
    public function test_manifest_chain_uuid_and_composite_genesis_references_fail_closed(array $attributes, int $code): void
    {
        $genesis = $this->genesis();
        $this->manifest($genesis);
        $this->assertSqlRejected($code, fn () => $this->manifest($genesis, $attributes));
    }

    public static function invalidChains(): array
    {
        return [
            'zero' => [['generation_sequence' => 0], 4025],
            'duplicate sequence' => [[], 1062],
            'second without predecessor' => [['generation_sequence' => 2], 4025],
            'partial null predecessor' => [['generation_sequence' => 2, 'previous_generation_sequence' => 1], 4025],
            'jump' => [['generation_sequence' => 3, 'previous_generation_sequence' => 1, 'previous_manifest_digest' => hash('sha256', '{"schema":"synthetic-manifest"}')], 4025],
            'missing predecessor' => [['generation_sequence' => 3, 'previous_generation_sequence' => 2, 'previous_manifest_digest' => str_repeat('a', 64)], 1452],
            'wrong predecessor digest' => [['generation_sequence' => 2, 'previous_generation_sequence' => 1, 'previous_manifest_digest' => str_repeat('a', 64)], 1452],
            'wrong genesis digest' => [['generation_sequence' => 2, 'previous_generation_sequence' => 1, 'previous_manifest_digest' => hash('sha256', '{"schema":"synthetic-manifest"}'), 'genesis_digest' => str_repeat('a', 64)], 1452],
            'uuid uppercase' => [['generation_sequence' => 2, 'generation_run_id' => 'ABCDEFAB-1234-4123-8123-123456789abc', 'previous_generation_sequence' => 1, 'previous_manifest_digest' => hash('sha256', '{"schema":"synthetic-manifest"}')], 4025],
            'uuid not v4' => [['generation_sequence' => 2, 'generation_run_id' => 'abcdefab-1234-1123-8123-123456789abc', 'previous_generation_sequence' => 1, 'previous_manifest_digest' => hash('sha256', '{"schema":"synthetic-manifest"}')], 4025],
        ];
    }

    public function test_manifest_chaining_uniqueness_and_restrict_updates(): void
    {
        $genesis = $this->genesis();
        $first = $this->manifest($genesis);
        $second = $this->manifest($genesis, ['generation_sequence' => 2, 'previous_generation_sequence' => 1, 'previous_manifest_digest' => $first['manifest_digest']]);
        $this->assertSqlRejected(1451, fn () => DB::table('league_generation_manifests')->where('id', $first['id'])->delete());
        $this->assertSqlRejected(1451, fn () => DB::table('league_generation_manifests')->where('id', $first['id'])->update(['manifest_digest' => str_repeat('b', 64)]));
        $this->assertSqlRejected(1451, fn () => DB::table('league_category_geneses')->where('id', $genesis['id'])->update(['genesis_digest' => str_repeat('b', 64)]));
        $this->assertSqlRejected(1062, fn () => $this->manifest($genesis, ['generation_sequence' => 3, 'previous_generation_sequence' => 2, 'previous_manifest_digest' => $second['manifest_digest'], 'generation_run_id' => $first['generation_run_id']]));
        $this->assertSqlRejected(1062, fn () => $this->genesis(Category::find($genesis['category_id'])));
        $other = $this->genesis();
        $this->assertSqlRejected(1452, fn () => $this->manifest($genesis, ['category_id' => $other['category_id']]));
        // MATCH SIMPLE permits the first generation's NULL predecessor fields.
        $this->assertSame(2, DB::table('league_generation_manifests')->count());
    }

    #[DataProvider('invalidObservations')]
    public function test_observation_null_context_origin_version_and_digest_rules(array $attributes, int $code): void
    {
        $genesis = $this->genesis();
        $manifest = $this->manifest($genesis);
        $this->assertSqlRejected($code, fn () => $this->observation($genesis, $manifest, $attributes));
    }

    public static function invalidObservations(): array
    {
        return [
            'manifest null id' => [['manifest_id' => null], 4025],
            'manifest null digest' => [['manifest_digest' => null], 4025],
            'manifest wrong digest' => [['manifest_digest' => str_repeat('a', 64)], 1452],
            'genesis wrong digest' => [['genesis_digest' => str_repeat('a', 64)], 1452],
            'unmanifested with refs' => [['generation_context' => 'before_first_generation'], 4025],
            'unmanifested partial refs' => [['generation_context' => 'legacy_unproven', 'manifest_id' => null], 4025],
            'unknown context' => [['generation_context' => 'unknown'], 4025],
            'uppercase context' => [['generation_context' => 'MANIFESTED_GENERATION'], 4025],
            'confirmation null' => [['confirmation_version' => null], 4025],
            'confirmation zero' => [['confirmation_version' => 0], 4025],
            'legacy with version' => [['observation_origin' => 'legacy_observation', 'generation_context' => 'legacy_unproven', 'manifest_id' => null, 'manifest_digest' => null], 4025],
            'legacy with manifested context' => [['observation_origin' => 'legacy_observation', 'confirmation_version' => null], 4025],
        ];
    }

    public function test_observation_cross_category_references_uniqueness_and_application_limits(): void
    {
        $genesis = $this->genesis();
        $manifest = $this->manifest($genesis);
        $other = $this->genesis();
        $otherManifest = $this->manifest($other);
        $this->assertSqlRejected(1452, fn () => $this->observation($genesis, $otherManifest));
        $this->assertSqlRejected(1452, fn () => $this->observation($genesis, $manifest, ['genesis_id' => $other['id']]));
        // SQL checks positive versions, not the future writer's allowlist.
        $row = $this->observation($genesis, attributes: ['confirmation_version' => 99]);
        $this->assertSame(99, (int) DB::table('category_entry_withdrawal_observations')->find($row['id'])->confirmation_version);
        $this->assertSqlRejected(1062, fn () => $this->observation($genesis, attributes: ['withdrawal_id' => $row['withdrawal_id']]));
        $legacy = $this->genesis(attributes: ['boundary_kind' => 'legacy_boundary', 'boundary_origin' => 'legacy_observation']);
        $this->observation($legacy, attributes: ['generation_context' => 'legacy_unproven', 'observation_origin' => 'legacy_observation', 'confirmation_version' => null]);
        // Boundary/context compatibility and withdrawal->entry->category are
        // deliberately future application checks; no ALTER of historical keys.
        $this->observation($legacy, attributes: ['generation_context' => 'before_first_generation']);
        $this->assertSame(3, DB::table('category_entry_withdrawal_observations')->count());
    }

    #[DataProvider('deletionPaths')]
    public function test_genesis_only_allows_direct_and_ancestor_deletion(string $level, string $method): void
    {
        $category = Category::factory()->create();
        $genesis = $this->genesis($category);
        $this->deleteContainer($category, $level, $method);
        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
        $this->assertDatabaseMissing('league_category_geneses', ['id' => $genesis['id']]);
    }

    #[DataProvider('protectedDeletionPaths')]
    public function test_new_evidence_rejects_sql_model_and_mass_ancestor_deletion_atomically(string $evidence, string $level, string $method): void
    {
        $category = Category::factory()->create();
        $genesis = $this->genesis($category);
        if (in_array($evidence, ['instrumented_generation', 'audited_legacy_adoption'], true)) {
            $this->manifest($genesis, ['provenance_type' => $evidence]);
        } else {
            $manifest = $evidence === 'manifested_generation' ? $this->manifest($genesis) : null;
            $this->observation($genesis, $manifest, ['generation_context' => $evidence]);
        }
        // Both CASCADE and SET NULL branches must roll back, even when MariaDB
        // visits an unprotected sibling first.
        $sibling = Category::factory()->create(['championship_id' => $category->championship_id]);
        $this->genesis($sibling);
        $player = Player::factory()->create();
        CategoryRegistration::factory()->create(['category_id' => $sibling->id, 'player_id' => $player->id]);
        Team::factory()->create(['category_id' => $sibling->id]);
        ChampionshipRegistrationRequest::query()->create(['championship_id' => $category->championship_id, 'user_id' => $player->user_id, 'player_id' => $player->id, 'suggested_category_id' => $sibling->id, 'status' => 'pending']);
        $before = $this->provenanceSnapshot();
        $this->assertSqlRejected(1451, fn () => $this->deleteContainer($category, $level, $method));
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public static function deletionPaths(): array
    {
        $cases = [];
        foreach (['category', 'championship', 'season'] as $level) {
            foreach (['sql', 'model', 'mass'] as $method) {
                $cases[$level.' '.$method] = [$level, $method];
            }
        }

        return $cases;
    }

    public static function protectedDeletionPaths(): array
    {
        $cases = [];
        foreach (['instrumented_generation', 'audited_legacy_adoption', 'before_first_generation', 'legacy_unproven', 'manifested_generation'] as $evidence) {
            foreach (self::deletionPaths() as $label => $path) {
                $cases[$evidence.' '.$label] = [$evidence, ...$path];
            }
        }

        return $cases;
    }

    #[DataProvider('participantPaths')]
    public function test_observation_blocks_alternative_participant_cascades(string $type, string $path): void
    {
        $category = Category::factory()->create();
        $entry = CategoryEntry::factory()->{$type === 'team' ? 'teamEntry' : 'playerEntry'}()->create(['category_id' => $category->id]);
        $genesis = $this->genesis($category);
        $withdrawal = DB::table('category_entry_withdrawals')->insertGetId(['category_entry_id' => $entry->id, 'actor_user_id' => User::factory()->create()->id, 'reason' => 'SQL', 'confirmed_digest' => str_repeat('a', 64), 'withdrawn_at' => now()]);
        $this->observation($genesis, attributes: ['withdrawal_id' => $withdrawal]);
        $target = match ($path) {
            'withdrawal' => ['category_entry_withdrawals', $withdrawal],
            'entry' => ['category_entries', $entry->id],
            'team' => ['teams', $entry->team_id],
            'player' => ['players', $entry->player_id],
            'user' => ['users', $entry->player->user_id],
        };
        $before = $this->provenanceSnapshot();
        $this->assertSqlRejected(1451, fn () => DB::table($target[0])->where('id', $target[1])->delete());
        $this->assertSqlRejected(1451, fn () => DB::table('league_category_geneses')->where('id', $genesis['id'])->delete());
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public static function participantPaths(): array
    {
        return [['player', 'withdrawal'], ['player', 'entry'], ['player', 'player'], ['player', 'user'], ['team', 'team'], ['team', 'entry']];
    }

    public function test_observed_manifest_and_genesis_are_protected_but_direct_leaf_deletes_are_not_append_only(): void
    {
        $genesis = $this->genesis();
        $manifest = $this->manifest($genesis);
        $observation = $this->observation($genesis, $manifest);
        $this->assertSqlRejected(1451, fn () => DB::table('league_generation_manifests')->where('id', $manifest['id'])->delete());
        $this->assertSqlRejected(1451, fn () => DB::table('league_category_geneses')->where('id', $genesis['id'])->delete());
        // This documents the SQL boundary; operational writers must prohibit it.
        DB::table('category_entry_withdrawal_observations')->where('id', $observation['id'])->delete();
        DB::table('league_generation_manifests')->where('id', $manifest['id'])->delete();
        $this->assertSame(0, DB::table('league_generation_manifests')->count());
        $this->assertSame(1, DB::table('league_category_geneses')->count());
    }

    #[DataProvider('historicalEvidenceDeletionPaths')]
    public function test_new_observation_does_not_protect_every_historical_evidence_child(string $path): void
    {
        $category = Category::factory()->create();
        $genesis = $this->genesis($category);
        $row = $this->observation($genesis);
        $entryId = DB::table('category_entry_withdrawals')->find($row['withdrawal_id'])->category_entry_id;
        $away = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id]);
        $previousWinner = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id]);
        $round = Round::factory()->create(['category_id' => $category->id]);
        $match = GameMatch::factory()->create(['round_id' => $round->id, 'home_entry_id' => $entryId, 'away_entry_id' => $away->id, 'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => $entryId]);
        DB::table('category_entry_withdrawal_matches')->insert(['withdrawal_id' => $row['withdrawal_id'], 'game_match_id' => $match->id, 'action' => 'legacy_annulled', 'previous_status' => 'validated', 'previous_home_score' => 10, 'previous_away_score' => 0, 'previous_winner_entry_id' => $previousWinner->id]);
        match ($path) {
            'match' => DB::table('game_matches')->where('id', $match->id)->delete(),
            'round' => DB::table('rounds')->where('id', $round->id)->delete(),
            'away' => DB::table('category_entries')->where('id', $away->id)->delete(),
            'previous_winner' => DB::table('category_entries')->where('id', $previousWinner->id)->delete(),
        };
        $this->assertSame(0, DB::table('category_entry_withdrawal_matches')->count());
        $this->assertSame(1, DB::table('category_entry_withdrawals')->count());
        $this->assertSame(1, DB::table('category_entry_withdrawal_observations')->count());
    }

    public static function historicalEvidenceDeletionPaths(): array
    {
        return [['match'], ['round'], ['away'], ['previous_winner']];
    }

    public function test_manifest_ids_by_value_do_not_prevent_removing_replaceable_scheduled_fixtures(): void
    {
        $category = Category::factory()->create();
        $home = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id]);
        $away = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id]);
        $round = Round::factory()->create(['category_id' => $category->id]);
        $match = GameMatch::factory()->create(['round_id' => $round->id, 'home_entry_id' => $home->id, 'away_entry_id' => $away->id, 'status' => 'scheduled']);
        $genesis = $this->genesis($category);
        $payload = json_encode(['round_id' => $round->id, 'match_id' => $match->id, 'entries' => [$home->id, $away->id]], JSON_THROW_ON_ERROR);
        $manifest = $this->manifest($genesis, ['manifest_payload' => $payload, 'manifest_digest' => hash('sha256', $payload)]);
        DB::table('rounds')->where('id', $round->id)->delete();
        $this->assertDatabaseMissing('game_matches', ['id' => $match->id]);
        $this->assertSame($payload, DB::table('league_generation_manifests')->find($manifest['id'])->manifest_payload);
        $this->assertSqlRejected(1451, fn () => $category->delete());
    }

    public function test_new_fk_do_not_replace_existing_guards_for_doubles_membership_and_live_result_authorship(): void
    {
        $category = Category::factory()->create();
        $team = Team::factory()->create(['category_id' => $category->id]);
        $player = Player::factory()->create();
        $team->players()->attach($player->id, ['role_in_team' => 'front']);
        $genesis = $this->genesis($category);
        $this->manifest($genesis);
        // A member deletion cascades to membership, not the team entry. SQL
        // alone has no universal retention guarantee; G0.1 guards still apply.
        DB::table('players')->where('id', $player->id)->delete();
        $this->assertDatabaseHas('teams', ['id' => $team->id, 'category_id' => $category->id]);
        $this->assertSame(0, DB::table('team_members')->where('team_id', $team->id)->count());
        $home = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id]);
        $away = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id]);
        $author = User::factory()->create();
        $round = Round::factory()->create(['category_id' => $category->id]);
        $match = GameMatch::factory()->create(['round_id' => $round->id, 'home_entry_id' => $home->id, 'away_entry_id' => $away->id, 'status' => 'scheduled', 'winner_entry_id' => $home->id, 'submitted_by' => $author->id, 'validated_by' => $author->id]);
        DB::table('users')->where('id', $author->id)->delete();
        DB::table('category_entries')->where('id', $home->id)->delete();
        // Deleting a side removes the match; its winner reference also has a
        // historical SET NULL route, independently of provenance by value.
        $this->assertDatabaseMissing('game_matches', ['id' => $match->id]);
        $this->assertSame(1, DB::table('league_generation_manifests')->count());
    }

    private function insertFor(string $table, array $attributes): array
    {
        return match ($table) {
            'league_category_geneses' => $this->genesis(attributes: $attributes),
            'league_generation_manifests' => $this->manifest($this->genesis(), $attributes),
            'category_entry_withdrawal_observations' => $this->observation($this->genesis(), attributes: $attributes),
        };
    }

    private function deleteContainer(Category $category, string $level, string $method): void
    {
        $model = match ($level) {
            'category' => $category,
            'championship' => Championship::findOrFail($category->championship_id),
            'season' => Season::findOrFail($category->championship->season_id),
        };
        match ($method) {
            'sql' => DB::table($model->getTable())->where('id', $model->id)->delete(),
            'model' => $model->delete(),
            'mass' => $model::query()->whereKey($model->id)->delete(),
        };
    }
}
