<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialCupWinner;
use App\Models\CategoryOfficialLeagueRow;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryRegistration;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\CompetitionHistory\CompetitionDestructionScope as Scope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome as Outcome;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\TestCase;

class CompetitiveHistoryEvidenceTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesResultRevisionFixtures;
    use DatabaseTruncation;

    private function evaluate(Scope $scope)
    {
        return app(CompetitionDestructiveTransaction::class)->run(fn ($tx) => app(CompetitiveHistoryProtection::class)
            ->evaluate($tx, app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope), $scope));
    }

    public function test_preparatory_and_unused_fixtures_are_allowed_without_mutation(): void
    {
        $category = Category::factory()->create();
        $this->assertSame(Outcome::ALLOW_CORE, $this->evaluate(Scope::category($category->id))->outcome);
        CategoryRegistration::factory()->create(['category_id' => $category->id]);
        $team = Team::factory()->create(['category_id' => $category->id]);
        CategoryEntry::factory()->create(['category_id' => $category->id, 'entry_type' => 'team', 'team_id' => $team->id, 'player_id' => null]);
        $this->genesis($category);
        $match = $this->revisionMatch($category);
        $cup = $this->revisionMatch($category);
        $cup->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
        $before = $this->provenanceSnapshot();
        foreach ([Scope::category($category->id), Scope::championship($category->championship_id),
            Scope::season($category->championship->season_id), Scope::league($category->championship_id), Scope::cup($category->id), Scope::finals($category->id)] as $scope) {
            $result = $this->evaluate($scope);
            $this->assertSame(Outcome::ALLOW_CORE, $result->outcome);
            $this->assertArrayHasKey($category->id, $result->evidence->coordinates);
        }
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    #[DataProvider('sporting')]
    public function test_actual_sporting_signals_and_legacy_states(array $state, Outcome $outcome): void
    {
        $match = $this->revisionMatch();
        if (isset($state['winner_entry_id'])) {
            $state['winner_entry_id'] = $match->home_entry_id;
        }
        if (isset($state['submitted_by'])) {
            $state['submitted_by'] = User::factory()->create()->id;
        }
        if (isset($state['validated_by'])) {
            $state['validated_by'] = User::factory()->create()->id;
        }
        DB::table('game_matches')->where('id', $match->id)->update($state);
        $this->assertSame($outcome, $this->evaluate(Scope::category($match->round->category_id))->outcome);
    }

    public static function sporting(): array
    {
        return [
            [['home_score' => 0], Outcome::DENY_PROTECTED], [['away_score' => 0], Outcome::DENY_PROTECTED],
            [['winner_entry_id' => 1], Outcome::DENY_PROTECTED], [['submitted_by' => 1], Outcome::DENY_PROTECTED],
            [['validated_by' => 1], Outcome::DENY_PROTECTED], [['status' => 'submitted'], Outcome::DENY_PROTECTED],
            [['status' => 'under_review'], Outcome::DENY_PROTECTED], [['status' => 'validated'], Outcome::DENY_PROTECTED],
            [['status' => 'postponed'], Outcome::DEFER_PRODUCT], [['status' => 'cancelled'], Outcome::DEFER_PRODUCT],
            [['status' => 'cancelled', 'home_score' => 0], Outcome::DENY_PROTECTED],
        ];
    }

    #[DataProvider('history')]
    public function test_persisted_evidence_cannot_be_neutralized_by_empty_live_results(string $kind): void
    {
        $match = $this->revisionMatch();
        $category = $match->round->category;
        match ($kind) {
            'reset' => $this->insertRevision($match, ['event_kind' => 'admin_reset_result']),
            'status' => $this->insertRevision($match, ['event_kind' => 'admin_status_changed']),
            'manifest' => $this->manifest($this->genesis($category)),
            'observation' => $this->observation($this->genesis($category)),
            'withdrawal' => $this->withdrawalEvidence($match),
            'withdrawn-only' => DB::table('category_entries')->where('id', $match->home_entry_id)->update(['status' => 'withdrawn']),
            'official' => CategoryOfficialResult::factory()->create(['category_id' => $category->id]),
            'reopened' => CategoryOfficialResult::factory()->reopened()->create(['category_id' => $category->id]),
            'report' => DB::table('match_result_reports')->insert([
                'game_match_id' => $match->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
                'side' => 'home', 'home_score' => 10, 'away_score' => 0, 'status' => 'submitted',
            ]),
        };
        $before = $this->provenanceSnapshot();
        $this->assertSame(Outcome::DENY_PROTECTED, $this->evaluate(Scope::category($category->id))->outcome);
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public static function history(): array
    {
        return array_map(fn ($kind) => [$kind], ['reset', 'status', 'manifest', 'observation', 'withdrawal', 'withdrawn-only', 'official', 'reopened', 'report']);
    }

    #[DataProvider('reschedules')]
    public function test_rescheduling_decision_is_distinct_from_a_calendar_edit(string $status, Outcome $expected): void
    {
        $match = $this->revisionMatch();
        DB::table('match_reschedule_requests')->insert([
            'game_match_id' => $match->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
            'side' => 'home', 'requested_scheduled_date' => '2027-07-03 17:00:00', 'requested_venue_id' => Venue::factory()->create()->id,
            'status' => $status,
        ]);
        $this->assertSame($expected, $this->evaluate(Scope::category($match->round->category_id))->outcome);
    }

    public static function reschedules(): array
    {
        return [['submitted', Outcome::DEFER_PRODUCT], ['validated', Outcome::DENY_PROTECTED]];
    }

    #[DataProvider('payments')]
    public function test_payment_strings_are_raw_and_only_affected_ancestor_data_defers(string $value, Outcome $expected): void
    {
        $category = Category::factory()->create();
        DB::table('championship_registration_requests')->insert([
            'championship_id' => $category->championship_id, 'suggested_category_id' => $category->id,
            'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
            'payment_status' => $value,
        ]);
        $this->assertSame(Outcome::ALLOW_CORE, $this->evaluate(Scope::category($category->id))->outcome);
        $this->assertSame($expected, $this->evaluate(Scope::championship($category->championship_id))->outcome);
        $this->assertSame($expected, $this->evaluate(Scope::season($category->championship->season_id))->outcome);
    }

    public static function payments(): array
    {
        return array_map(fn ($s) => [$s, in_array($s, ['pending', 'not_required']) ? Outcome::ALLOW_CORE : Outcome::DEFER_PRODUCT], ['pending', 'not_required', 'paid', 'refunded', 'failed', 'legacy_unknown', 'PAID']);
    }

    public function test_protected_descendant_precedes_pending_without_discarding_either_reason(): void
    {
        $a = $this->revisionMatch();
        $b = Category::factory()->create(['championship_id' => $a->round->category->championship_id]);
        $this->revisionMatch($b)->update(['status' => 'postponed']);
        $this->insertRevision($a);
        $result = $this->evaluate(Scope::championship($b->championship_id));
        $this->assertSame(Outcome::DENY_PROTECTED, $result->outcome);
        $this->assertArrayHasKey('result_revisions', $result->evidence->protected);
        $this->assertArrayHasKey('DE-1', $result->evidence->unresolved);
        $this->assertSame(2, count($result->evidence->coordinates));
    }

    public function test_calendar_scope_preserves_unaffected_semifinal_history_and_does_not_infer_manifest_membership(): void
    {
        $match = $this->revisionMatch();
        $category = $match->round->category;
        $match->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal']);
        $this->insertRevision($match);
        $this->manifest($this->genesis($category));
        $final = $this->revisionMatch($category);
        $final->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
        $this->assertSame(Outcome::ALLOW_CORE, $this->evaluate(Scope::finals($category->id))->outcome);
        $this->assertSame(Outcome::DENY_PROTECTED, $this->evaluate(Scope::cup($category->id))->outcome);
        $this->insertRevision($final);
        $this->assertSame(Outcome::DENY_PROTECTED, $this->evaluate(Scope::finals($category->id))->outcome);
    }

    #[DataProvider('externalReferences')]
    public function test_external_references_fail_before_foreign_locking_reads(string $edge): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        match ($edge) {
            'outgoing' => $own->update(['home_entry_id' => $foreign->home_entry_id]),
            'incoming' => $foreign->update(['home_entry_id' => $own->home_entry_id]),
            'revision' => $this->insertRevision($own, ['category_id' => $foreign->round->category_id]),
            'cause' => $this->withdrawalEvidence($own) && DB::table('category_entry_withdrawal_matches')->where('game_match_id', $own->id)->update(['game_match_id' => $foreign->id]),
        };
        $this->expectException(CompetitionScopeIntegrityException::class);
        $this->evaluate(Scope::category($own->round->category_id));
    }

    public static function externalReferences(): array
    {
        return [['outgoing'], ['incoming'], ['revision'], ['cause']];
    }

    public function test_empty_genesis_and_manifest_only_categories_are_distinct(): void
    {
        $category = Category::factory()->create();
        $genesis = $this->genesis($category);
        $this->assertSame(Outcome::ALLOW_CORE, $this->evaluate(Scope::category($category->id))->outcome);
        $this->manifest($genesis);
        $result = $this->evaluate(Scope::category($category->id));
        $this->assertSame(Outcome::DENY_PROTECTED, $result->outcome);
        $this->assertSame(0, $result->evidence->preparatory['fixtures']);
    }

    public function test_official_snapshot_protects_a_calendar_and_foreign_sources_are_not_followed(): void
    {
        $match = $this->revisionMatch();
        $official = CategoryOfficialResult::factory()->create(['category_id' => $match->round->category_id]);
        $snapshot = [
            'official_result_id' => $official->id, 'source_game_match_id' => $match->id, 'source_round_id' => $match->round_id,
            'home_entry_id' => $match->home_entry_id, 'away_entry_id' => $match->away_entry_id,
            'home_score' => 10, 'away_score' => 0, 'winner_entry_id' => $match->home_entry_id,
        ];
        DB::table('category_official_result_match_snapshots')->insert($snapshot);
        $this->assertSame(Outcome::DENY_PROTECTED, $this->evaluate(Scope::league($match->round->category->championship_id))->outcome);
        $foreign = $this->revisionMatch();
        DB::table('category_official_result_match_snapshots')->update(['source_round_id' => $foreign->round_id]);
        $this->expectException(CompetitionScopeIntegrityException::class);
        $this->evaluate(Scope::category($match->round->category_id));
    }

    public function test_missing_revision_schema_is_a_technical_failure_not_permission(): void
    {
        $category = Category::factory()->create();
        DB::statement('RENAME TABLE game_match_result_revisions TO e6_test_unavailable_revisions');
        try {
            $this->evaluate(Scope::category($category->id));
            $this->fail('Missing schema must fail closed');
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame(1146, $e->databaseError);
            $this->assertSame('rolled_back', $e->outcome);
        } finally {
            DB::statement('RENAME TABLE e6_test_unavailable_revisions TO game_match_result_revisions');
        }
    }

    public function test_external_withdrawal_observation_is_detected_without_a_foreign_mutex(): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        [$withdrawal] = $this->withdrawalEvidence($own);
        $this->observation($this->genesis($foreign->round->category), attributes: ['withdrawal_id' => $withdrawal]);
        $this->expectException(CompetitionScopeIntegrityException::class);
        $this->evaluate(Scope::category($own->round->category_id));
    }

    #[DataProvider('officialProjections')]
    public function test_official_source_projections_preserve_scope_without_identity_data(string $kind): void
    {
        $match = $this->revisionMatch();
        if ($kind === 'cup') {
            $match->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
        }
        $official = CategoryOfficialResult::factory()->create(['category_id' => $match->round->category_id, 'competition_part' => $kind]);
        $attributes = ['official_result_id' => $official->id, 'source_entry_id' => $match->home_entry_id, 'source_player_id' => 999999];
        if ($kind === 'cup') {
            $row = CategoryOfficialCupWinner::factory()->create([...$attributes, 'source_final_match_id' => $match->id]);
            $table = 'category_official_cup_winners';
        } else {
            $row = CategoryOfficialLeagueRow::factory()->create($attributes);
            $table = 'category_official_league_rows';
        }
        $result = $this->evaluate(Scope::category($match->round->category_id));
        $this->assertSame(Outcome::DENY_PROTECTED, $result->outcome);
        $this->assertSame(1, $result->evidence->protected['official_sources']);
        $this->assertSame(['category_id' => $match->round->category_id, 'championship_id' => $match->round->category->championship_id, 'season_id' => $match->round->category->championship->season_id], $result->evidence->entityScopes[$table][$row->id]);
        $this->assertStringNotContainsString($row->display_name_snapshot, json_encode($result->evidence, JSON_THROW_ON_ERROR));
    }

    public static function officialProjections(): array
    {
        return [['league'], ['cup']];
    }

    public function test_one_scope_per_root_prevents_late_mutex_expansion(): void
    {
        $a = Category::factory()->create();
        $b = Category::factory()->create();
        $this->expectException(\LogicException::class);
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($a, $b): void {
            app(CompetitiveHistoryEvidenceReader::class)->read($tx, Scope::category($a->id));
            app(CompetitiveHistoryEvidenceReader::class)->read($tx, Scope::category($b->id));
        });
    }

    public function test_postponement_with_own_protected_evidence_is_not_an_unresolved_legacy_case(): void
    {
        foreach (['revision', 'report', 'request', 'cause'] as $kind) {
            $match = $this->revisionMatch();
            $match->update(['status' => 'postponed']);
            match ($kind) {
                'revision' => $this->insertRevision($match, ['event_kind' => 'admin_status_changed']),
                'report' => DB::table('match_result_reports')->insert([
                    'game_match_id' => $match->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
                    'side' => 'home', 'home_score' => 10, 'away_score' => 0, 'status' => 'submitted',
                ]),
                'request' => DB::table('match_reschedule_requests')->insert([
                    'game_match_id' => $match->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
                    'side' => 'home', 'requested_scheduled_date' => '2027-07-03 17:00:00', 'requested_venue_id' => Venue::factory()->create()->id, 'status' => 'validated',
                ]),
                'cause' => $this->withdrawalEvidence($match),
            };
            $result = $this->evaluate(Scope::category($match->round->category_id));
            $this->assertSame(Outcome::DENY_PROTECTED, $result->outcome);
            $this->assertSame([], $result->evidence->unresolved);
        }
    }

    public function test_only_the_requested_entity_is_normalized_as_model_not_found(): void
    {
        $this->expectException(ModelNotFoundException::class);
        $this->evaluate(Scope::category(999999));
    }
}
