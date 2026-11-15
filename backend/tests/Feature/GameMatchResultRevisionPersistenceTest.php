<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Team;
use App\Models\User;
use App\Support\Migrations\GameMatchResultRevisionMigration as Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\TestCase;

class GameMatchResultRevisionPersistenceTest extends TestCase
{
    use CreatesLeagueProvenanceFixtures;
    use CreatesResultRevisionFixtures;
    use RefreshDatabase;

    public function test_effective_schema_contains_the_exact_reviewed_columns_indexes_checks_collations_and_fk_actions(): void
    {
        Migration::verifyTable(DB::connection()->getPdo(), Migration::TABLES[0]);
        $this->assertSame(0, DB::table(Migration::TABLES[0])->count());
        $columns = DB::select("SELECT COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='game_match_result_revisions' ORDER BY ORDINAL_POSITION");
        $this->assertCount(26, $columns);
        $this->assertNotContains('actor_name_snapshot', array_column($columns, 'COLUMN_NAME'));
        $this->assertNotContains('updated_at', array_column($columns, 'COLUMN_NAME'));
        foreach ($columns as $column) {
            if ($column->COLLATION_NAME !== null) {
                $this->assertContains($column->COLLATION_NAME, ['ascii_bin', 'utf8mb4_bin']);
            }
        }
        $fks = DB::select("SELECT CONSTRAINT_NAME, DELETE_RULE, UPDATE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='game_match_result_revisions'");
        $this->assertCount(6, $fks);
        foreach ($fks as $fk) {
            $this->assertSame('RESTRICT', $fk->DELETE_RULE);
            $this->assertSame('RESTRICT', $fk->UPDATE_RULE);
        }
        $cause = DB::select("SELECT COLUMN_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME='fk_gmrr_cause_match'");
        $this->assertSame('cause_game_match_id', $cause[0]->COLUMN_NAME);
        $this->assertSame('game_match_id', $cause[0]->REFERENCED_COLUMN_NAME);
        $index = DB::select("SHOW INDEX FROM category_entry_withdrawal_matches WHERE Key_name='category_entry_withdrawal_matches_match_unique'");
        $this->assertCount(1, $index);
        $this->assertSame(0, (int) $index[0]->Non_unique);
        $this->assertSame('game_match_id', $index[0]->Column_name);
    }

    public function test_positive_legacy_chain_nulls_timestamp_precision_and_byte_preservation(): void
    {
        $match = $this->revisionMatch();
        $first = $this->insertRevision($match, ['reason' => 'Motivo UTF-8: corrección', 'before_state_payload' => '{ "score": null, "text": "á" }']);
        $second = $this->insertRevision($match, [
            'revision_sequence' => 2, 'coverage_kind' => 'continuous', 'previous_revision_sequence' => 1,
            'previous_revision_digest' => $first['revision_digest'],
        ]);
        $row = (array) DB::table(Migration::TABLES[0])->where('id', $first['id'])->first();
        $this->assertSame('2026-11-15 10:00:00.123456', $row['recorded_at']);
        $this->assertSame($first['before_state_payload'], $row['before_state_payload']);
        $this->assertNull($row['manifest_id']);
        $this->assertSqlRejected(1451, fn () => DB::table(Migration::TABLES[0])->where('id', $first['id'])->delete());
        $this->assertSame(2, DB::table(Migration::TABLES[0])->count());
        $this->assertSame(2, $second['revision_sequence']);
    }

    #[DataProvider('invalidChecks')]
    public function test_checks_reject_invalid_values_without_rows(array $changes): void
    {
        $row = $this->revisionRow($this->revisionMatch(), $changes);
        $this->assertSqlRejected(4025, fn () => DB::table(Migration::TABLES[0])->insert($row));
        $this->assertSame(0, DB::table(Migration::TABLES[0])->count());
    }

    public static function invalidChecks(): array
    {
        $cases = [
            'category zero' => ['category_id' => 0], 'match zero' => ['game_match_id' => 0],
            'schema zero' => ['schema_version' => 0],
            'sequence zero' => ['revision_sequence' => 0], 'schema unknown' => ['schema_version' => 2],
            'sequence one continuous' => ['coverage_kind' => 'continuous'],
            'sequence one predecessor' => ['previous_revision_sequence' => 1],
            'sequence one digest' => ['previous_revision_digest' => str_repeat('a', 64)],
            'second missing predecessor' => ['revision_sequence' => 2, 'coverage_kind' => 'continuous'],
            'non immediate predecessor' => ['revision_sequence' => 3, 'coverage_kind' => 'continuous', 'previous_revision_sequence' => 1, 'previous_revision_digest' => str_repeat('a', 64)],
            'zero previous sequence' => ['revision_sequence' => 2, 'coverage_kind' => 'continuous', 'previous_revision_sequence' => 0, 'previous_revision_digest' => str_repeat('a', 64)],
            'unknown coverage' => ['coverage_kind' => 'unknown'], 'coverage padded' => ['coverage_kind' => 'first_observed '],
            'baseline forbidden' => ['event_kind' => 'baseline_observed'], 'event case' => ['event_kind' => 'ADMIN_SET_RESULT'], 'event padded' => ['event_kind' => 'admin_set_result '],
            'unknown event' => ['event_kind' => 'other'], 'invalid uuid' => ['operation_id' => 'invalid'],
            'uuid version' => ['operation_id' => '00000000-0000-1000-8000-000000000000'],
            'uuid variant' => ['operation_id' => '00000000-0000-4000-0000-000000000000'],
            'uuid uppercase' => ['operation_id' => 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA'],
            'context padded' => ['generation_context' => 'legacy_unproven '], 'actor padded' => ['actor_kind' => 'system '],
            'context unknown' => ['generation_context' => 'before_first_generation'],
            'manifested nulls' => ['generation_context' => 'manifested_generation'],
            'legacy digest only' => ['manifest_digest' => str_repeat('a', 64)],
            'withdrawal without cause' => ['event_kind' => 'withdrawal_not_played'],
            'system user id' => ['actor_source_user_id' => 1], 'system key null' => ['actor_system_key' => null],
            'system key uppercase' => ['actor_system_key' => 'System'], 'system key blank' => ['actor_system_key' => ' '],
            'unknown actor' => ['actor_kind' => 'unknown'], 'user missing id' => ['actor_kind' => 'user', 'actor_system_key' => null],
            'user zero' => ['actor_kind' => 'user', 'actor_source_user_id' => 0, 'actor_system_key' => null],
            'user with system key' => ['actor_kind' => 'user', 'actor_source_user_id' => 1],
            'writer blank' => ['writer_version' => " \t"], 'reason blank' => ['reason' => " \n"],
        ];
        foreach (['command_digest', 'revision_digest'] as $field) {
            foreach (['uppercase' => str_repeat('A', 64), 'short' => str_repeat('a', 63), 'nonhex' => str_repeat('g', 64)] as $kind => $value) {
                $cases[$field.' '.$kind] = [$field => $value];
            }
        }
        foreach (['before_state_payload', 'after_state_payload', 'causal_payload'] as $field) {
            $cases[$field.' invalid json'] = [$field => '{'];
        }

        return array_map(fn ($changes) => [$changes], $cases);
    }

    #[DataProvider('allowedEvents')]
    public function test_all_declared_events_accept_valid_discriminants(string $event): void
    {
        $match = $this->revisionMatch();
        $attributes = ['event_kind' => $event];
        if (str_starts_with($event, 'withdrawal_')) {
            [$withdrawal, $evidence] = $this->withdrawalEvidence($match);
            if ($event === 'withdrawal_legacy_annulled') {
                DB::table('category_entry_withdrawal_matches')->where('id', $evidence)->update([
                    'action' => 'legacy_annulled', 'previous_status' => 'validated',
                    'previous_home_score' => 10, 'previous_away_score' => 7, 'previous_winner_entry_id' => $match->home_entry_id,
                ]);
            }
            $attributes += ['cause_withdrawal_id' => $withdrawal, 'cause_game_match_id' => $match->id];
        }
        $row = $this->insertRevision($match, $attributes);
        $this->assertDatabaseHas(Migration::TABLES[0], ['id' => $row['id'], 'event_kind' => $event]);
    }

    public static function allowedEvents(): array
    {
        return array_map(fn ($event) => [$event], [
            'report_submitted', 'reports_agreed', 'reports_disagreed', 'admin_set_result',
            'admin_validate_result', 'admin_correct_result', 'admin_reset_result',
            'admin_status_changed', 'admin_attribution_changed', 'conflict_resolved',
            'withdrawal_not_played', 'withdrawal_legacy_annulled',
        ]);
    }

    public function test_optional_context_null_semantics_have_no_partial_fk_escape(): void
    {
        $match = $this->revisionMatch();
        $manifest = $this->manifest($this->genesis($match->round->category));
        [$withdrawal] = $this->withdrawalEvidence($match);
        foreach ([
            ['manifest_id' => $manifest['id']],
            ['generation_context' => 'manifested_generation', 'manifest_id' => $manifest['id']],
            ['generation_context' => 'manifested_generation', 'manifest_digest' => $manifest['manifest_digest']],
            ['event_kind' => 'withdrawal_not_played', 'cause_withdrawal_id' => $withdrawal],
            ['event_kind' => 'withdrawal_not_played', 'cause_game_match_id' => $match->id],
            ['cause_withdrawal_id' => $withdrawal], ['cause_game_match_id' => $match->id],
            ['revision_sequence' => 2, 'coverage_kind' => 'continuous', 'previous_revision_sequence' => 1],
            ['revision_sequence' => 2, 'coverage_kind' => 'continuous', 'previous_revision_digest' => str_repeat('a', 64)],
        ] as $changes) {
            $this->assertSqlRejected(4025, fn () => $this->insertRevision($match, $changes));
        }
    }

    public function test_previous_winner_alternative_cascade_cannot_remove_causal_evidence(): void
    {
        $match = $this->revisionMatch();
        [$withdrawal, $evidence] = $this->withdrawalEvidence($match);
        $foreignEntry = CategoryEntry::factory()->playerEntry()->create();
        DB::table('category_entry_withdrawal_matches')->where('id', $evidence)->update([
            'action' => 'legacy_annulled', 'previous_status' => 'validated',
            'previous_home_score' => 10, 'previous_away_score' => 7, 'previous_winner_entry_id' => $foreignEntry->id,
        ]);
        $revision = $this->insertRevision($match, ['event_kind' => 'withdrawal_legacy_annulled', 'cause_withdrawal_id' => $withdrawal, 'cause_game_match_id' => $match->id]);
        $this->assertSqlRejected(1451, fn () => $foreignEntry->delete());
        $this->assertDatabaseHas(Migration::TABLES[0], ['id' => $revision['id']]);
        $this->assertDatabaseHas('category_entry_withdrawal_matches', ['id' => $evidence]);
    }

    public function test_causal_withdrawal_correspondence_still_requires_application_validation(): void
    {
        $match = $this->revisionMatch();
        $this->withdrawalEvidence($match);
        [$otherWithdrawal] = $this->withdrawalEvidence($this->revisionMatch());
        // Both scalar FKs are valid. SQL proves the evidence match, not the
        // evidence's withdrawal/category/participant correspondence.
        $revision = $this->insertRevision($match, ['event_kind' => 'withdrawal_not_played', 'cause_withdrawal_id' => $otherWithdrawal, 'cause_game_match_id' => $match->id]);
        $this->assertDatabaseHas(Migration::TABLES[0], ['id' => $revision['id']]);
    }

    public function test_uniqueness_and_predecessor_identity_fail_closed(): void
    {
        $match = $this->revisionMatch();
        $first = $this->insertRevision($match);
        $this->assertSqlRejected(1062, fn () => $this->insertRevision($match));
        $next = ['revision_sequence' => 2, 'coverage_kind' => 'continuous', 'previous_revision_sequence' => 1, 'previous_revision_digest' => $first['revision_digest']];
        $this->assertSqlRejected(1062, fn () => $this->insertRevision($match, $next + ['operation_id' => $first['operation_id']]));
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, array_replace($next, ['previous_revision_digest' => str_repeat('a', 64)])));
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($this->revisionMatch(), $next));
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, array_replace($next, ['category_id' => Category::factory()->create()->id])));
    }

    public function test_manifest_fk_binds_id_category_and_digest(): void
    {
        $match = $this->revisionMatch();
        $g = $this->genesis($match->round->category);
        $manifest = $this->manifest($g);
        $context = ['generation_context' => 'manifested_generation', 'manifest_id' => $manifest['id'], 'manifest_digest' => $manifest['manifest_digest']];
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, array_replace($context, ['manifest_digest' => str_repeat('b', 64)])));
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, array_replace($context, ['category_id' => Category::factory()->create()->id])));
        $this->insertRevision($match, $context);
        $this->assertSqlRejected(1451, fn () => DB::table('league_generation_manifests')->where('id', $manifest['id'])->delete());
    }

    public function test_causal_fk_and_check_prove_match_identity_and_protect_both_withdrawal_tables(): void
    {
        $match = $this->revisionMatch();
        [$withdrawal, $evidence] = $this->withdrawalEvidence($match);
        $context = ['event_kind' => 'withdrawal_not_played', 'cause_withdrawal_id' => $withdrawal, 'cause_game_match_id' => $match->id];
        $other = $this->revisionMatch();
        $this->withdrawalEvidence($other);
        $this->assertSqlRejected(4025, fn () => $this->insertRevision($match, array_replace($context, ['cause_game_match_id' => $other->id])));
        $this->assertSqlRejected(4025, fn () => $this->insertRevision($match, array_replace($context, ['event_kind' => 'admin_set_result'])));
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, array_replace($context, ['cause_withdrawal_id' => 999999999])));
        $this->insertRevision($match, $context);
        $this->assertSqlRejected(1451, fn () => DB::table('category_entry_withdrawals')->where('id', $withdrawal)->delete());
        $this->assertSqlRejected(1451, fn () => DB::table('category_entry_withdrawal_matches')->where('id', $evidence)->delete());
    }

    public function test_causal_reference_requires_existing_evidence_for_the_revised_match(): void
    {
        $match = $this->revisionMatch();
        [$withdrawal] = $this->withdrawalEvidence($this->revisionMatch());
        $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, ['event_kind' => 'withdrawal_legacy_annulled', 'cause_withdrawal_id' => $withdrawal, 'cause_game_match_id' => $match->id]));
    }

    public function test_category_and_match_foreign_keys_and_not_nulls(): void
    {
        $match = $this->revisionMatch();
        foreach (['category_id', 'game_match_id'] as $field) {
            $this->assertSqlRejected(1452, fn () => $this->insertRevision($match, [$field => 999999999]));
        }
        foreach (['category_id', 'game_match_id', 'revision_sequence', 'coverage_kind', 'event_kind', 'operation_id', 'command_digest', 'generation_context', 'recorded_at', 'schema_version', 'writer_version', 'actor_kind', 'before_state_payload', 'after_state_payload', 'causal_payload', 'revision_digest'] as $field) {
            $this->assertSqlRejected(1048, fn () => $this->insertRevision($match, [$field => null]));
        }
    }

    #[DataProvider('cascadePaths')]
    public function test_parent_cascades_cannot_destroy_revisions_or_siblings(string $path): void
    {
        $match = $this->revisionMatch();
        $category = $match->round->category;
        $sibling = Category::factory()->create(['championship_id' => $category->championship_id]);
        if ($path === 'team') {
            $team = Team::factory()->create(['category_id' => $category->id]);
            $entry = CategoryEntry::factory()->create(['category_id' => $category->id, 'entry_type' => 'team', 'team_id' => $team->id, 'player_id' => null]);
            $match->update(['home_entry_id' => $entry->id]);
        }
        $revision = $this->insertRevision($match);
        [$table, $id] = match ($path) {
            'match' => ['game_matches', $match->id], 'round' => ['rounds', $match->round_id],
            'home' => ['category_entries', $match->home_entry_id], 'away' => ['category_entries', $match->away_entry_id],
            'player' => ['players', $match->homeEntry->player_id],
            'user' => ['users', $match->homeEntry->player->user_id], 'team' => ['teams', $team->id],
            'category' => ['categories', $category->id], 'championship' => ['championships', $category->championship_id],
            'season' => ['seasons', $category->championship->season_id],
        };
        $this->assertSqlRejected(1451, fn () => DB::table($table)->where('id', $id)->delete());
        $this->assertDatabaseHas(Migration::TABLES[0], ['id' => $revision['id']]);
        $this->assertModelExists($match);
        $this->assertModelExists($sibling);
    }

    public static function cascadePaths(): array
    {
        return array_map(fn ($path) => [$path], ['match', 'round', 'home', 'away', 'player', 'user', 'team', 'category', 'championship', 'season']);
    }

    public function test_genesis_alone_does_not_prevent_category_deletion(): void
    {
        $category = Category::factory()->create();
        $genesis = $this->genesis($category);
        $category->delete();
        $this->assertDatabaseMissing('league_category_geneses', ['id' => $genesis['id']]);
    }

    public function test_actor_reference_survives_permitted_account_deletion_without_name_retention(): void
    {
        $actor = User::factory()->create();
        $revision = $this->insertRevision($this->revisionMatch(), ['actor_kind' => 'user', 'actor_source_user_id' => $actor->id, 'actor_system_key' => null]);
        $actor->delete();
        $this->assertDatabaseHas(Migration::TABLES[0], ['id' => $revision['id'], 'actor_source_user_id' => $actor->id]);
    }

    public function test_sql_does_not_claim_application_semantics_or_universal_append_only(): void
    {
        // JSON_VALID is syntax only; category/match consistency and hash contents
        // are application work in a later stage. No triggers or writers are added.
        $revision = $this->insertRevision($this->revisionMatch(), ['category_id' => Category::factory()->create()->id, 'before_state_payload' => 'null']);
        $this->assertSame(1, DB::table(Migration::TABLES[0])->where('id', $revision['id'])->update(['reason' => 'SQL privileged mutation']));
    }
}
