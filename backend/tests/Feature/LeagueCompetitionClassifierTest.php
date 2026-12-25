<?php

namespace Tests\Feature;

use App\Enums\ChampionshipType;
use App\Services\LeagueCompetition\ClassifyLeagueCompetitionService;
use App\Services\LeagueCompetition\CompetitionSnapshot;
use App\Services\LeagueCompetition\CompetitionState;
use App\Services\LeagueCompetition\FixtureOutcome;
use App\Services\LeagueCompetition\InvalidCompetitionSnapshot;
use App\Services\MatchScoreRulesService;
use App\Services\Ranking\BuildCategoryLeagueTableService;
use App\Services\Ranking\ResolveMatchBasePointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class LeagueCompetitionClassifierTest extends TestCase
{
    use CreatesOfficialLeagueFixture;
    use RefreshDatabase;

    #[DataProvider('sportingCases')]
    public function test_genuine_results_use_existing_scoring_and_classification_is_pure(string $type, int $loser, bool $reverse): void
    {
        $data = $this->snapshot($type);
        $target = $type === 'singles' ? 10 : 12;
        foreach ($data['matches'] as &$m) {
            $m['home_score'] = $reverse ? $loser : $target;
            $m['away_score'] = $reverse ? $target : $loser;
            $m['winner_entry_id'] = $m[$reverse ? 'away_entry_id' : 'home_entry_id'];
        }
        unset($m);
        $snapshot = new CompetitionSnapshot(...$data);
        $before = serialize($snapshot);
        $persisted = DB::table('game_matches')->orderBy('id')->get()->toJson();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $state = app(ClassifyLeagueCompetitionService::class)->classify($snapshot);
        $this->assertSame([], DB::getQueryLog(), 'Classification must perform zero SQL, including reads.');
        DB::disableQueryLog();
        $this->assertSame($before, serialize($snapshot));
        $this->assertSame($persisted, DB::table('game_matches')->orderBy('id')->get()->toJson());
        $this->assertTrue($state->structurallyComplete);
        $this->assertSame('original_cohort_unproven', $state->provenanceStatus());
        $this->assertSame(['original_cohort_unproven'], $this->codes($state));
        $this->assertCount(3, $state->rankingMatches);
        $this->assertSame($data['matches'], $state->rankingMatches);
        foreach ($state->fixtures as $fixture) {
            $this->assertSame(FixtureOutcome::GenuineEligible, $fixture->outcome);
        }
        $table = app(BuildCategoryLeagueTableService::class)->build(
            collect($data['entries'])->map(fn (array $r): object => (object) $r),
            collect($state->rankingMatches)->map(fn (array $r): object => (object) $r),
        );
        $this->assertSame(9, $table->rows->sum('points'));
        $expected = app(ResolveMatchBasePointsService::class)->resolve($reverse ? $loser : $target, $reverse ? $target : $loser);
        $this->assertSame($loser < 8 ? 3 : 2, $expected[$reverse ? 'away_points' : 'home_points']);
        $this->assertSame($loser < 8 ? 0 : 1, $expected[$reverse ? 'home_points' : 'away_points']);
    }

    public static function sportingCases(): iterable
    {
        foreach (['singles', 'doubles'] as $type) {
            foreach ([0, 7, 8, $type === 'singles' ? 9 : 11] as $loser) {
                foreach ([false, true] as $reverse) {
                    yield "$type-$loser-".(int) $reverse => [$type, $loser, $reverse];
                }
            }
        }
    }

    #[DataProvider('withdrawalCases')]
    public function test_withdrawals_exclude_both_opponents_without_creating_points(string $type, int $count, string $action): void
    {
        $data = $this->snapshot($type);
        $original = $data['matches'];
        for ($i = 0; $i < $count; $i++) {
            $this->withdraw($data, $i);
        }
        if ($action !== 'preserve') {
            foreach ($data['matches'] as $i => $m) {
                if ($this->involvesWithdrawn($data, $m)) {
                    $this->cancel($data, $i, $action);
                }
            }
        }
        $before = serialize($data);
        $state = $this->classify($data);
        $this->assertSame($before, serialize($data));
        $this->assertTrue($state->structurallyComplete);
        $this->assertSame(['original_cohort_unproven', 'insufficient_eligible_entries'], $this->codes($state));
        $this->assertCount($count === 1 ? 1 : 0, $state->rankingMatches);
        $this->assertCount(3, $state->fixtures);
        $this->assertCount(3, array_unique(array_column($state->fixtures, 'matchId')));
        foreach ($state->fixtures as $i => $fixture) {
            $affected = $this->involvesWithdrawn($data, $data['matches'][$i]);
            $expected = ! $affected ? FixtureOutcome::GenuineEligible : match ($action) {
                'preserve' => FixtureOutcome::GenuineWithdrawn,
                'not_played' => FixtureOutcome::NotPlayed,
                'legacy_annulled' => FixtureOutcome::LegacyAnnulled,
            };
            $this->assertSame($expected, $fixture->outcome);
        }
        if ($action === 'preserve') {
            $this->assertSame($original, $data['matches']);
        }
        $table = app(BuildCategoryLeagueTableService::class)->build(
            collect($data['entries'])->whereIn('id', $state->eligibleEntries)->map(fn (array $r): object => (object) $r),
            collect($state->rankingMatches)->map(fn (array $r): object => (object) $r),
        );
        $this->assertSame(count($state->rankingMatches) * 3, $table->rows->sum('points'));
        $this->assertSame(count($state->rankingMatches) * 2, $table->rows->sum('played'));
    }

    public static function withdrawalCases(): iterable
    {
        foreach (['singles', 'doubles'] as $type) {
            foreach ([1, 2, 3] as $count) {
                foreach (['preserve', 'not_played', 'legacy_annulled'] as $action) {
                    yield "$type-$count-$action" => [$type, $count, $action];
                }
            }
        }
    }

    #[DataProvider('contradictions')]
    public function test_contradictions_override_terminal_outcomes(string $case, string $code): void
    {
        $data = $this->snapshot('singles');
        $this->withdraw($data, 0);
        $matchIndex = collect($data['matches'])->search(fn (array $m): bool => $this->involvesWithdrawn($data, $m));
        $this->cancel($data, $matchIndex, 'not_played');
        $id = $data['matches'][$matchIndex]['id'];
        $m = &$data['matches'][$matchIndex];
        $ev = &$data['withdrawalMatches'][0];
        switch ($case) {
            case 'live score': $m['home_score'] = 0;
                break;
            case 'live winner': $m['winner_entry_id'] = $m['home_entry_id'];
                break;
            case 'live actor': $m['validated_by'] = 99;
                break;
            case 'wrong previous status': $ev['previous_status'] = 'validated';
                break;
            case 'previous score': $ev['previous_home_score'] = 0;
                break;
            case 'previous actor': $ev['previous_submitted_by'] = 99;
                break;
            case 'fake legacy': $ev['action'] = 'legacy_annulled';
                break;
            case 'unknown action': $ev['action'] = 'other';
                break;
            case 'missing cause': $ev['withdrawal_id'] = 999999;
                break;
            case 'wrong cause':
                $other = array_values(array_diff(array_column($data['entries'], 'id'), [$m['home_entry_id'], $m['away_entry_id']]))[0];
                foreach ($data['entries'] as $i => $e) {
                    if ($e['id'] === $other) {
                        $this->withdraw($data, $i);
                    }
                }
                $ev['withdrawal_id'] = $data['withdrawals'][1]['id'];
                break;
            case 'duplicate evidence': $copy = $ev;
                $copy['id'] = 999;
                $data['withdrawalMatches'][] = $copy;
                break;
            case 'restored genuine':
                $m['status'] = 'validated';
                $m['home_score'] = 10;
                $m['away_score'] = 0;
                $m['winner_entry_id'] = $m['home_entry_id'];
                break;
            case 'status without record': $data['withdrawals'] = [];
                break;
            case 'record without status': $data['entries'][0]['status'] = 'approved';
                break;
            case 'foreign entry': $data['entries'][0]['category_id']++;
                break;
        }
        unset($m, $ev);
        $state = $this->classify($data);
        $this->assertContains($code, $this->codes($state));
        $fixture = collect($state->fixtures)->firstWhere('matchId', $id);
        $this->assertSame(FixtureOutcome::Inconsistent, $fixture->outcome);
        $this->assertNotContains($id, array_column($state->rankingMatches, 'id'));
    }

    public static function contradictions(): iterable
    {
        yield ['live score', 'cancelled_result_present'];
        yield ['live winner', 'cancelled_result_present'];
        yield ['live actor', 'cancelled_result_present'];
        yield ['wrong previous status', 'invalid_not_played_previous_state'];
        yield ['previous score', 'invalid_not_played_previous_state'];
        yield ['previous actor', 'invalid_not_played_previous_state'];
        yield ['fake legacy', 'invalid_legacy_previous_state'];
        yield ['unknown action', 'unknown_withdrawal_action'];
        yield ['missing cause', 'invalid_withdrawal_cause'];
        yield ['wrong cause', 'invalid_withdrawal_cause'];
        yield ['duplicate evidence', 'duplicate_withdrawal_evidence'];
        yield ['restored genuine', 'withdrawal_evidence_live_result'];
        yield ['status without record', 'withdrawal_status_mismatch'];
        yield ['record without status', 'withdrawal_status_mismatch'];
        yield ['foreign entry', 'foreign_or_missing_entry'];
    }

    #[DataProvider('calendarCases')]
    public function test_calendar_damage_is_separate_from_unproven_provenance(string $case, string $code): void
    {
        $data = $this->snapshot('singles');
        switch ($case) {
            case 'missing fixture': array_pop($data['matches']);
                break;
            case 'missing round': array_pop($data['rounds']);
                break;
            case 'foreign round': $data['rounds'][0]['category_id']++;
                break;
            case 'mixed round metadata': $data['rounds'][0]['phase'] = null;
                break;
            case 'duplicate pair': $copy = $data['matches'][0];
                $copy['id'] = 999;
                $data['matches'][] = $copy;
                break;
            case 'round collision': $data['matches'][1]['round_id'] = $data['matches'][0]['round_id'];
                break;
            case 'invalid order': $data['rounds'][0]['order'] = 0;
                break;
            case 'duplicate order': $data['rounds'][0]['order'] = $data['rounds'][1]['order'];
                break;
            case 'foreign side': $data['matches'][0]['home_entry_id'] = 999;
                break;
            case 'missing side': $data['matches'][0]['home_entry_id'] = null;
                break;
            case 'self pair': $data['matches'][0]['away_entry_id'] = $data['matches'][0]['home_entry_id'];
                break;
            case 'absent eligible':
                $e = $data['entries'][0];
                $e['id'] = 999;
                $e['player_id'] = 999;
                $data['entries'][] = $e;
                $data['players'][] = ['id' => 999, 'user_id' => 999];
                break;
        }
        $state = $this->classify($data);
        $this->assertFalse($state->structurallyComplete);
        $this->assertContains($code, $this->codes($state));
        $this->assertSame('original_cohort_unproven', $state->provenanceStatus());
        $this->assertContains('original_cohort_unproven', $this->codes($state));
        $this->assertCount(count($data['matches']), $state->fixtures);
    }

    public static function calendarCases(): iterable
    {
        yield ['missing fixture', 'missing_pairing'];
        yield ['missing round', 'invalid_fixture_round'];
        yield ['foreign round', 'invalid_round'];
        yield ['mixed round metadata', 'invalid_round'];
        yield ['duplicate pair', 'duplicate_pairing'];
        yield ['round collision', 'entry_repeated_in_round'];
        yield ['invalid order', 'invalid_round'];
        yield ['duplicate order', 'duplicate_round_order'];
        yield ['foreign side', 'foreign_or_missing_entry'];
        yield ['missing side', 'foreign_or_missing_entry'];
        yield ['self pair', 'self_pairing'];
        yield ['absent eligible', 'eligible_entry_absent_from_calendar'];
    }

    public function test_withdrawn_without_fixtures_does_not_prove_prescheduling_withdrawal(): void
    {
        $data = $this->snapshot('singles');
        $e = $data['entries'][0];
        $e['id'] = 999;
        $e['player_id'] = 999;
        $data['entries'][] = $e;
        $data['players'][] = ['id' => 999, 'user_id' => 999];
        $this->withdraw($data, 3);
        $state = $this->classify($data);
        $this->assertTrue($state->structurallyComplete);
        $this->assertTrue($state->hasMinimumEligibleEntries());
        $this->assertNotContains(999, $state->scheduledCohort);
        $this->assertContains('withdrawn_entry_without_fixtures', $this->codes($state));
        $this->assertContains('original_cohort_unproven', $this->codes($state));
    }

    public function test_ordinary_cancellation_and_pending_reports_and_requests_remain_unresolved(): void
    {
        $data = $this->snapshot('singles');
        foreach (['scheduled', 'postponed', 'submitted', 'under_review', 'cancelled'] as $status) {
            $d = $data;
            $m = &$d['matches'][0];
            $m['status'] = $status;
            foreach (['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'] as $field) {
                $m[$field] = null;
            }
            unset($m);
            $state = $this->classify($d);
            $this->assertSame($status === 'cancelled' ? FixtureOutcome::Ambiguous : FixtureOutcome::Pending, $state->fixtures[0]->outcome);
            $this->assertCount(2, $state->rankingMatches);
            $e = collect($d['entries'])->firstWhere('id', $d['matches'][0]['home_entry_id']);
            $p = collect($d['players'])->firstWhere('id', $e['player_id']);
            $d['reports'][] = ['id' => 1, 'game_match_id' => $d['matches'][0]['id'], 'side' => 'home', 'player_id' => $p['id'], 'user_id' => $p['user_id'], 'home_score' => 10, 'away_score' => 0, 'status' => 'submitted', 'comment' => null];
            $this->assertContains('unresolved_reports', $this->codes($this->classify($d)));
        }
        $m = $data['matches'][0];
        foreach (['home', 'away'] as $i => $side) {
            $e = collect($data['entries'])->firstWhere('id', $m[$side.'_entry_id']);
            $p = collect($data['players'])->firstWhere('id', $e['player_id']);
            $data['requests'][] = ['id' => $i + 1, 'game_match_id' => $m['id'], 'side' => $side, 'status' => 'validated', 'player_id' => $p['id'], 'user_id' => $p['user_id'], 'requested_scheduled_date' => '2026-11-14 10:00:00', 'requested_venue_id' => 1, 'comment' => null];
        }
        $this->assertSame(FixtureOutcome::GenuineEligible, $this->classify($data)->fixtures[0]->outcome);
        $data['requests'][0]['status'] = 'submitted';
        $state = $this->classify($data);
        $this->assertContains('pending_reschedule', $this->codes($state));
        $this->assertSame(FixtureOutcome::Ambiguous, $state->fixtures[0]->outcome);
        $single = $data;
        array_pop($single['requests']);
        $this->assertSame(FixtureOutcome::Ambiguous, $this->classify($single)->fixtures[0]->outcome);
        $data['requests'][0]['side'] = 'wrong';
        $this->assertSame(FixtureOutcome::Inconsistent, $this->classify($data)->fixtures[0]->outcome);
    }

    public function test_score_validation_service_is_authoritative(): void
    {
        $data = $this->snapshot('doubles');
        $this->mock(MatchScoreRulesService::class)->shouldReceive('validate')->times(3)->andThrow(new \InvalidArgumentException('opaque diagnostic'));
        $state = $this->classify($data);
        $this->assertSame([], $state->rankingMatches);
        foreach ($state->fixtures as $fixture) {
            $this->assertSame(FixtureOutcome::Inconsistent, $fixture->outcome);
            $this->assertSame('invalid_validated_result', $fixture->issues[0]->code);
        }
    }

    public function test_legacy_rounds_and_historical_reports_are_preserved_but_bad_authorship_blocks(): void
    {
        $data = $this->snapshot('singles');
        foreach ($data['rounds'] as &$r) {
            $r['phase'] = null;
            $r['stage'] = null;
        }
        unset($r);
        $m = $data['matches'][0];
        $e = collect($data['entries'])->firstWhere('id', $m['home_entry_id']);
        $p = collect($data['players'])->firstWhere('id', $e['player_id']);
        $data['reports'][] = ['id' => 1, 'game_match_id' => $m['id'], 'side' => 'home', 'player_id' => $p['id'], 'user_id' => $p['user_id'], 'status' => 'conflict', 'home_score' => 10, 'away_score' => 0, 'comment' => null];
        $this->assertTrue($this->classify($data)->structurallyComplete);
        $this->assertSame(FixtureOutcome::GenuineEligible, $this->classify($data)->fixtures[0]->outcome);
        $entryIndex = array_search($e['id'], array_column($data['entries'], 'id'), true);
        $this->withdraw($data, $entryIndex);
        $this->cancel($data, 0, 'legacy_annulled');
        $this->assertSame(FixtureOutcome::LegacyAnnulled, $this->classify($data)->fixtures[0]->outcome);
        $data['reports'][0]['user_id'] = 999;
        $this->assertSame(FixtureOutcome::Inconsistent, $this->classify($data)->fixtures[0]->outcome);
    }

    #[DataProvider('identityCases')]
    public function test_doubles_identity_and_evidence_corruption_block(string $case, string $code): void
    {
        $data = $this->snapshot('doubles');
        switch ($case) {
            case 'team category': $data['teams'][0]['category_id']++;
                break;
            case 'missing team': array_shift($data['teams']);
                break;
            case 'role': $data['members'][0]['role_in_team'] = 'other';
                break;
            case 'missing member': array_shift($data['members']);
                break;
            case 'missing player': array_shift($data['players']);
                break;
            case 'shared player': $data['members'][2]['player_id'] = $data['members'][0]['player_id'];
                break;
            case 'entry type': $data['entries'][0]['entry_type'] = 'player';
                break;
            case 'withdrawal member':
                $this->withdraw($data, 0);
                $data['withdrawals'][0]['affected_player_id'] = 999;
                break;
            case 'foreign evidence':
                $data['withdrawalMatches'][] = ['id' => 1, 'game_match_id' => 999, 'withdrawal_id' => 999, 'action' => 'not_played', 'previous_status' => 'scheduled', 'previous_home_score' => null, 'previous_away_score' => null, 'previous_winner_entry_id' => null, 'previous_submitted_by' => null, 'previous_validated_by' => null];
                break;
        }
        $state = $this->classify($data);
        $this->assertContains($code, $this->codes($state));
        $this->assertSame('original_cohort_unproven', $state->provenanceStatus());
        if ($case !== 'foreign evidence') {
            $this->assertNotContains($data['entries'][0]['id'], $state->eligibleEntries);
            foreach ($data['matches'] as $i => $m) {
                if (in_array($data['entries'][0]['id'], [$m['home_entry_id'], $m['away_entry_id']], true)) {
                    $this->assertSame(FixtureOutcome::Inconsistent, $state->fixtures[$i]->outcome);
                }
            }
        }
    }

    public static function identityCases(): iterable
    {
        foreach (['team category', 'missing team', 'role', 'missing member', 'missing player', 'entry type'] as $case) {
            yield [$case, 'invalid_entry_identity'];
        }
        yield ['shared player', 'player_in_multiple_entries'];
        yield ['withdrawal member', 'invalid_withdrawal_member'];
        yield ['foreign evidence', 'foreign_fixture_evidence'];
    }

    public function test_invalid_scores_and_winners_are_inconsistent_in_live_and_legacy_results(): void
    {
        $data = $this->snapshot('doubles');
        foreach ([[10, 0, 'home'], [12, 12, 'home'], [-1, 12, 'away'], [13, 0, 'home'], [12, null, 'home'], [12, 0, 'away']] as [$home, $away, $winner]) {
            $d = $data;
            $d['matches'][0]['home_score'] = $home;
            $d['matches'][0]['away_score'] = $away;
            $d['matches'][0]['winner_entry_id'] = $d['matches'][0][$winner.'_entry_id'];
            $this->assertSame(FixtureOutcome::Inconsistent, $this->classify($d)->fixtures[0]->outcome);
            $entryId = $d['matches'][0]['home_entry_id'];
            $entryIndex = array_search($entryId, array_column($d['entries'], 'id'), true);
            $this->withdraw($d, $entryIndex);
            $this->cancel($d, 0, 'legacy_annulled');
            $state = $this->classify($d);
            $this->assertSame(FixtureOutcome::Inconsistent, $state->fixtures[0]->outcome);
            $this->assertContains('invalid_legacy_previous_state', $this->codes($state));
        }
    }

    public function test_incomplete_calendar_does_not_contaminate_valid_fixture_outcomes(): void
    {
        $data = $this->snapshot('singles');
        array_pop($data['matches']);
        $state = $this->classify($data);
        $this->assertFalse($state->structurallyComplete);
        $this->assertContains('incomplete_round', $this->codes($state));
        $this->assertCount(2, $state->rankingMatches);
        foreach ($state->fixtures as $fixture) {
            $this->assertSame(FixtureOutcome::GenuineEligible, $fixture->outcome);
        }
    }

    #[DataProvider('evenCalendars')]
    public function test_even_calendars_preserve_bilateral_exclusion_and_unproven_provenance(string $type, int $count, string $case): void
    {
        $data = $this->snapshot($type, $count);
        if ($case === 'missing pairing') {
            array_pop($data['matches']);
        } elseif ($case === 'missing round') {
            $removed = array_pop($data['rounds']);
            $data['matches'] = array_values(array_filter($data['matches'], fn (array $m): bool => $m['round_id'] !== $removed['id']));
        } elseif ($case === 'two withdrawals') {
            $this->withdraw($data, 0);
            $this->withdraw($data, 1);
        }
        $before = serialize($data);
        $state = $this->classify($data);
        $this->assertSame($before, serialize($data));
        $this->assertSame($count, count($state->scheduledCohort));
        $this->assertSame('original_cohort_unproven', $state->provenanceStatus());
        $this->assertContains('original_cohort_unproven', $this->codes($state));
        $this->assertCount(count($data['matches']), $state->fixtures);
        $damaged = in_array($case, ['missing pairing', 'missing round'], true);
        $this->assertSame(! $damaged, $state->structurallyComplete);
        if ($damaged) {
            $this->assertContains('missing_pairing', $this->codes($state));
            $this->assertContains($case === 'missing round' ? 'invalid_round_count' : 'incomplete_round', $this->codes($state));
        }
        $expectedEligible = array_values(array_filter($data['matches'], fn (array $m): bool => ! $this->involvesWithdrawn($data, $m)));
        $this->assertSame($expectedEligible, $state->rankingMatches);
        foreach ($data['matches'] as $i => $m) {
            $this->assertSame($this->involvesWithdrawn($data, $m) ? FixtureOutcome::GenuineWithdrawn : FixtureOutcome::GenuineEligible, $state->fixtures[$i]->outcome);
        }
        if ($case === 'two withdrawals') {
            $this->assertCount($count - 2, $state->eligibleEntries);
            $this->assertCount($count === 4 ? 1 : 6, $state->rankingMatches);
            $this->assertSame($count === 6, $state->hasMinimumEligibleEntries());
            $this->assertSame($count === 4, in_array('insufficient_eligible_entries', $this->codes($state), true));
        }
    }

    public static function evenCalendars(): iterable
    {
        foreach (['singles', 'doubles'] as $type) {
            foreach (['complete', 'missing pairing', 'missing round', 'two withdrawals'] as $case) {
                yield "$type-4-$case" => [$type, 4, $case];
            }
            yield "$type-6-two-withdrawals" => [$type, 6, 'two withdrawals'];
        }
    }

    #[DataProvider('roundScopes')]
    public function test_all_category_round_metadata_is_reviewed_before_league_scope_is_selected(string $type, ?string $phase, ?string $stage, bool $recognizedCup): void
    {
        $data = $this->snapshot('singles', 4);
        $data['rounds'][] = ['id' => 999, 'category_id' => $data['categoryId'], 'name' => 'Otra ronda', 'order' => 4, 'type' => $type, 'phase' => $phase, 'stage' => $stage];
        $state = $this->classify($data);
        $this->assertSame($recognizedCup, $state->structurallyComplete);
        $this->assertSame(! $recognizedCup, in_array('invalid_round', $this->codes($state), true));
        $this->assertCount(6, $state->rankingMatches);
        $this->assertSame('original_cohort_unproven', $state->provenanceStatus());
    }

    public static function roundScopes(): iterable
    {
        foreach (['semifinal', 'final', 'third_place'] as $stage) {
            yield ['cup', 'cup', $stage, true];
        }
        yield ['league', null, 'matchday', false];
        yield ['cup', null, 'final', false];
        yield ['cup', 'cup', 'unknown', false];
        yield ['other', null, null, false];
    }

    public function test_missing_nullable_result_actor_rejects_input_before_classification(): void
    {
        $data = $this->snapshot('singles', 4);
        unset($data['matches'][0]['validated_by']);
        $this->mock(MatchScoreRulesService::class)->shouldNotReceive('validate');
        try {
            $this->classify($data);
            $this->fail('Incomplete input must not return fixture outcomes.');
        } catch (InvalidCompetitionSnapshot $e) {
            $this->assertSame('snapshot_missing_column', $e->issue->code);
            $this->assertSame('validated_by', $e->issue->context['column']);
            $this->assertSame('matches', $e->issue->context['group']);
        }
    }

    private function classify(array $data): CompetitionState
    {
        return app(ClassifyLeagueCompetitionService::class)->classify(new CompetitionSnapshot(...$data));
    }

    private function codes(CompetitionState $state): array
    {
        return array_column($state->blockingIssues, 'code');
    }

    private function snapshot(string $type, int $entryCount = 3): array
    {
        $f = $type === 'singles' ? $this->createReadySinglesLeague($entryCount) : $this->createReadyDoublesLeague($entryCount);
        // The shared fixture increments losing scores without a cap; larger
        // calendars need genuine valid results rather than those tie-break data.
        if ($entryCount > 3) {
            $target = app(MatchScoreRulesService::class)->targetScore($type);
            foreach ($f['matches'] as $match) {
                $match->update(['home_score' => $target, 'away_score' => 2, 'winner_entry_id' => $match->home_entry_id]);
            }
        }
        $read = fn (string $table, string $column, array $ids): array => DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()->map(fn ($r): array => (array) $r)->all();
        $teamIds = isset($f['teams']) ? $f['teams']->pluck('id')->all() : [];

        return [
            'categoryId' => $f['category']->id,
            'type' => ChampionshipType::from($type),
            'entries' => $read('category_entries', 'category_id', [$f['category']->id]),
            'rounds' => $read('rounds', 'category_id', [$f['category']->id]),
            'matches' => $read('game_matches', 'round_id', $f['rounds']->pluck('id')->all()),
            'withdrawals' => [], 'withdrawalMatches' => [],
            'teams' => $read('teams', 'id', $teamIds),
            'members' => $read('team_members', 'team_id', $teamIds),
            'players' => $read('players', 'id', $f['players']->pluck('id')->all()),
            'reports' => [], 'requests' => [],
        ];
    }

    private function withdraw(array &$data, int $index): void
    {
        $data['entries'][$index]['status'] = 'withdrawn';
        $data['withdrawals'][] = ['id' => count($data['withdrawals']) + 1, 'category_entry_id' => $data['entries'][$index]['id'], 'affected_player_id' => null, 'actor_user_id' => 1, 'reason' => 'Retirada de prueba', 'confirmed_digest' => str_repeat('a', 64), 'withdrawn_at' => '2026-11-13 10:00:00'];
    }

    private function involvesWithdrawn(array $data, array $m): bool
    {
        return collect($data['entries'])->where('status', 'withdrawn')->whereIn('id', [$m['home_entry_id'], $m['away_entry_id']])->isNotEmpty();
    }

    private function cancel(array &$data, int $index, string $action): void
    {
        $m = &$data['matches'][$index];
        $cause = collect($data['withdrawals'])->first(fn (array $w): bool => in_array($w['category_entry_id'], [$m['home_entry_id'], $m['away_entry_id']], true));
        $ev = ['id' => count($data['withdrawalMatches']) + 1, 'game_match_id' => $m['id'], 'withdrawal_id' => $cause['id'], 'action' => $action, 'previous_status' => $action === 'not_played' ? 'scheduled' : 'validated'];
        foreach (['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'] as $field) {
            $ev['previous_'.$field] = $action === 'not_played' ? null : $m[$field];
            $m[$field] = null;
        }
        $m['status'] = 'cancelled';
        $data['withdrawalMatches'][] = $ev;
    }
}
