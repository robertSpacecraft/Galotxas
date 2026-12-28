<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\LeagueAlreadyOfficialException;
use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\CategoryOfficialResult;
use App\Models\GameMatch;
use App\Models\PublicIdentityAuthorization;
use App\Models\User;
use App\Models\Venue;
use App\Services\CategoryArchiveService;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\EvaluateLegacyLeagueOfficializationReadinessService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\LeagueCompetition\LoadLeagueCompetitionSource;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\LeagueCompetition\VerifyLeagueOfficialSportV2;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\MatchScoreRulesService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultProtectedDeletionService;
use App\Services\OfficialResultSourceDigestService;
use App\Services\Ranking\ResolveMatchBasePointsService;
use App\Services\ReopenLeagueResultService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\AncestorRaceTestCase;
use Tests\Support\LegacyResultFlow;
use Throwable;

class LeagueOfficialEvidenceV2Test extends AncestorRaceTestCase
{
    private const DIGESTS = [
        'singles' => '422e56da0e691ff9d4b3c47a3148d00878f3960570d549592b5ff3ae8c478b3f',
        'manifested' => '7850c0ceef4b572186b664fd911d3aabe83277ed0352f8876d091f2f10a33658',
        'doubles' => 'c9f15000793a52b9791ebe033b127c5d32c1f93fa5441a6445ffbd11fa439f02',
        'precalendar' => '42c53781d582eb1be66893bf2bf49e6c8833fdd64f226e482fd779e21e17ea5e',
    ];

    private const TABLES = [
        'category_official_results',
        'category_official_result_sources',
        'category_official_result_participants',
        'category_official_league_rows',
        'category_official_result_match_snapshots',
    ];

    public static function vectors(): array
    {
        return ['singles' => ['singles'], 'manifested' => ['manifested'], 'doubles' => ['doubles'], 'precalendar' => ['precalendar']];
    }

    #[DataProvider('vectors')]
    public function test_official_vectors_are_issued_and_reconstructed_from_real_c4_sources(string $scenario): void
    {
        // A rolled-back fixture can leave a consumed AUTO_INCREMENT in an otherwise empty table.
        // The vector freezes these sporting IDs, including the IDs generated for rounds and matches.
        DB::connection()->getSchemaBuilder()->withoutForeignKeyConstraints(function (): void {
            foreach (['seasons', 'championships', 'categories', 'category_entries', 'players', 'teams', 'rounds',
                'game_matches', 'league_category_geneses', 'league_generation_manifests', 'game_match_result_revisions',
                'category_entry_withdrawals', 'category_entry_withdrawal_observations', 'category_entry_withdrawal_matches'] as $table) {
                DB::table($table)->truncate();
            }
        });
        $f = $this->completedLeague($scenario);
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $verified = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA);
        $payload = $verified['payload'];
        $canonical = Json::encode($payload);
        $path = base_path('tests/Fixtures/official-results/league-source-v2-'.$scenario.'.json');
        $this->assertSame(file_get_contents($path), $canonical);
        $this->assertSame(hash('sha256', $canonical), $result->source_digest);
        $this->assertSame(self::DIGESTS[$scenario], $result->source_digest);
        $genesis = DB::table('league_category_geneses')->sole();
        $manifest = DB::table('league_generation_manifests')->sole();
        $this->assertSame($genesis->genesis_payload, Json::encode($payload['provenance']['genesis']['document']));
        $this->assertSame($manifest->manifest_payload, Json::encode($payload['provenance']['manifests'][0]['document']));
        $this->assertDatabaseCount('category_official_league_rows', $scenario === 'manifested' ? 3 : 2);
        $this->assertDatabaseCount('category_official_result_participants', count($payload['sets']['P']));
        $this->assertDatabaseCount('category_official_result_match_snapshots', $scenario === 'manifested' ? 4 : 1);
        $this->assertSame(1, $result->version);
        $this->assertSame(1, $result->current_slot);
        $this->assertSame($payload['sets']['A'], $payload['sets']['S']);
        $this->assertSame($payload['sets']['E'], $result->leagueRows->pluck('source_entry_id')->sort()->values()->all());
        $this->assertSame($payload['sets']['P'], DB::table(self::TABLES[2])->orderBy('source_entry_id')->pluck('source_entry_id')->all());
        $this->assertSame($scenario === 'precalendar' ? 1 : 0, count(array_diff($payload['sets']['P'], $payload['sets']['A'])));
        $this->assertSame(in_array($scenario, ['precalendar', 'manifested'], true) ? 1 : 0, count(array_diff($payload['sets']['P'], $payload['sets']['E'])));
        $this->assertSame($scenario === 'doubles' ? 12 : 10, $payload['rules']['match_target_score']);
        $this->assertSame([], array_intersect(['scheduled_date', 'officialized_by_user_id', 'submitted_by', 'observation_digest', 'revision_digest', 'display_name_snapshot'],
            $this->allKeys($payload)));
        $changed = $payload;
        $changed['fixtures'][0]['state']['home_score'] = 99;
        $this->assertNotSame(Json::digest($changed), $result->source_digest);
        if ($scenario === 'manifested') {
            $this->assertContains('genuine_withdrawn', array_column($payload['fixtures'], 'outcome'));
            $cancelled = collect($payload['fixtures'])->where('outcome', 'not_played');
            $this->assertCount(2, $cancelled);
            foreach ($cancelled as $fixture) {
                $this->assertNull($fixture['state']['home_score']);
                $this->assertNotNull($fixture['withdrawal_cause']);
            }
        }
        if ($scenario === 'precalendar') {
            $retired = $payload['participants'][0];
            $this->assertFalse($retired['cohort_member']);
            $this->assertSame('before_first_generation', $retired['withdrawal']['context']);
            $this->assertNotEmpty($verified['identity'][$retired['id']]['display_name_snapshot']);
        }

        // Every sporting lookup during reconstruction must address only official tables.
        $queries = [];
        DB::listen(static function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });
        $this->assertSame($payload, app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload']);
        $this->assertNotEmpty($queries);
        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^select .* from `category_official_/', $sql);
        }
    }

    public function test_projected_digest_ignores_presentation_calendar_actor_and_recording_time(): void
    {
        $f = $this->completedLeague('singles');
        $loader = app(LoadLeagueCompetitionSource::class);
        $projector = app(LeagueOfficialSourceV2::class);
        $before = $projector->project($loader->read($f['category']->id));
        $f['players'][0]->update(['nickname' => 'Otro alias sintético']);
        DB::table('game_matches')->update(['scheduled_date' => '2027-07-04 18:00:00']);
        $this->travel(2)->days();
        $after = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, User::factory()->admin()->create(['active' => true]));
        $this->assertSame(Json::digest($before), $after->source_digest);
    }

    public function test_public_projection_resolves_minors_and_survives_later_identity_changes(): void
    {
        $f = $this->completedLeague('singles');
        $f['players'][0]->update(['birth_date' => '2020-01-01', 'nickname' => 'Alias menor']);
        $f['players'][1]->update(['birth_date' => '2013-01-01', 'nickname' => 'Alias autorizado']);
        config(['public_identity.authorization_enabled' => true]);
        PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $f['players'][1]->id, 'mode' => 'alias']);
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $verifier = app(VerifyLeagueOfficialResult::class);
        $identity = $verifier->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['identity'];
        $this->assertSame(['Participante', 'Alias autorizado'], array_column($identity, 'public_display_name'));
        $this->assertSame(['Alias menor', 'Alias autorizado'], array_column($identity, 'display_name_snapshot'));
        $f['players'][0]->update(['birth_date' => '1990-01-01', 'nickname' => 'Otro']);
        $this->assertSame($identity, $verifier->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['identity']);
    }

    public function test_reopened_evidence_remains_frozen_and_new_version_has_same_sporting_digest(): void
    {
        $f = $this->completedLeague('singles');
        $writer = app(OfficializeLeagueResultService::class);
        $first = $writer->officialize($f['category']->id, $f['admin']);
        $oldSource = DB::table(self::TABLES[1])->sole();
        $oldParticipants = DB::table(self::TABLES[2])->orderBy('id')->get()->toArray();
        app(ReopenLeagueResultService::class)->reopen($f['category']->id, $f['admin'], 'Revisión sintética', $first->id);
        $second = $writer->officialize($f['category']->id, $f['admin']);
        $this->assertSame(2, $second->version);
        $this->assertSame($first->source_digest, $second->source_digest);
        $this->assertEquals($oldSource, DB::table(self::TABLES[1])->where('official_result_id', $first->id)->sole());
        $this->assertEquals($oldParticipants, DB::table(self::TABLES[2])->where('official_result_id', $first->id)->orderBy('id')->get()->toArray());
        $this->assertSame('reopened', app(VerifyLeagueOfficialResult::class)->verify($first->id, LeagueOfficialSourceV2::SCHEMA)['root']['status']);
    }

    public function test_reconstructs_doubles_after_the_live_sporting_evidence_is_removed(): void
    {
        $f = $this->completedLeague('doubles');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $verifier = app(VerifyLeagueOfficialResult::class);
        $issued = $verifier->verify($result->id, LeagueOfficialSourceV2::SCHEMA);

        // Simulate absent live data in the disposable schema without changing the official aggregate.
        DB::connection()->getSchemaBuilder()->withoutForeignKeyConstraints(function (): void {
            foreach (['game_match_result_revisions', 'league_generation_manifests', 'league_category_geneses',
                'game_matches', 'rounds', 'category_entries', 'team_members', 'teams', 'players'] as $table) {
                DB::table($table)->truncate();
            }
        });

        $this->assertSame($issued, $verifier->verify($result->id, LeagueOfficialSourceV2::SCHEMA));
    }

    public function test_prior_manifests_remain_verifiable_after_replacing_the_live_calendar(): void
    {
        $f = $this->completedLeague('regenerated');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $manifests = $payload['provenance']['manifests'];
        $rows = DB::table('league_generation_manifests')->orderBy('generation_sequence')->get();
        $this->assertCount(2, $manifests);
        $this->assertSame([$rows[0]->manifest_payload, $rows[1]->manifest_payload], array_map(
            fn ($manifest) => Json::encode($manifest['document']), $manifests
        ));
        $this->assertSame($rows[0]->manifest_digest, $manifests[1]['previous_digest']);
        $this->assertFalse(DB::table('game_matches')->where('id', $manifests[0]['document']['fixtures'][0]['id'])->exists());
        $this->assertSame(array_column($manifests[1]['document']['fixtures'], 'id'), array_column($payload['fixtures'], 'id'));
    }

    public function test_both_withdrawn_sides_retain_the_original_single_causal_cancellation(): void
    {
        $f = $this->completedLeague('both');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $withdrawn = array_column(array_filter($payload['participants'], fn ($entry) => ! $entry['eligible']), 'id');
        $this->assertCount(2, $withdrawn);
        $fixture = collect($payload['fixtures'])->sole(fn ($fixture) => in_array($fixture['home_entry_id'], $withdrawn, true)
            && in_array($fixture['away_entry_id'], $withdrawn, true));
        $this->assertSame('not_played', $fixture['outcome']);
        $this->assertSame($payload['participants'][0]['withdrawal']['id'], $fixture['withdrawal_cause']['withdrawal_id']);
        $this->assertCount(1, $fixture['revisions']);
        $this->assertDatabaseCount('category_official_league_rows', 2);
    }

    public function test_real_report_revisions_keep_sides_scores_and_player_ids(): void
    {
        $f = $this->completedLeague('reports');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $fixture = $payload['fixtures'][0];
        $this->assertSame(['report_submitted', 'reports_agreed'], array_column($fixture['revisions'], 'event'));
        $this->assertSame(['home', 'away'], array_column($fixture['state']['reports'], 'side'));
        $this->assertSame([10, 10], array_column($fixture['state']['reports'], 'home_score'));
        $this->assertSame([8, 8], array_column($fixture['state']['reports'], 'away_score'));
        $this->assertSame($f['players'][0]->id + $f['players'][1]->id, array_sum(array_column($fixture['state']['reports'], 'player_id')));
    }

    #[TestWith(['direct', ['report_submitted'], ['validated'], [10, 8], ['score', 'winner', 'report', 'origin', 'event']])]
    #[TestWith(['dispute', ['report_submitted', 'reports_disagreed', 'conflict_resolved'], ['conflict', 'conflict'], [8, 10], ['score', 'origin', 'event', 'agreement']])]
    public function test_direct_validation_and_resolved_dispute_are_official_evidence(string $scenario, array $events, array $reports, array $score, array $forgeries): void
    {
        $f = $this->completedLeague($scenario);
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $fixture = $payload['fixtures'][0];
        $this->assertSame($events, array_column($fixture['revisions'], 'event'));
        $this->assertSame($reports, array_column($fixture['state']['reports'], 'status'));
        $this->assertSame($score, [$fixture['state']['home_score'], $fixture['state']['away_score']]);

        $verifier = app(VerifyLeagueOfficialSportV2::class);
        $verifier->verify($payload);
        foreach ($forgeries as $case) {
            $forged = $payload;
            $revisions = $payload['fixtures'][0]['revisions'];
            match ($case) {
                'score' => $revisions[0]['after']['home_score'] = 11,
                'winner' => $revisions[0]['after']['winner_entry_id'] = $fixture['away_entry_id'],
                'report' => $revisions[0]['after']['reports'][0]['status'] = 'submitted',
                'origin' => $revisions[0]['before']['status'] = 'postponed',
                'event' => $revisions[0]['event'] = 'reports_agreed',
                'agreement' => $revisions[1]['event'] = 'reports_agreed',
            };
            $forged['fixtures'][0]['revisions'] = $revisions;
            try {
                $verifier->verify($forged);
            } catch (OfficialResultSourceIntegrityException) {
                $this->addToAssertionCount(1);

                continue;
            }
            $this->fail('Se aceptó una revisión falsificada: '.$case);
        }
    }

    public function test_archive_cause_survives_reactivation_and_later_officialization(): void
    {
        $f = $this->completedLeague('archive');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $archive = DB::table('category_archive_events')->where('action', 'archived')->sole();
        $first = $payload['fixtures'][0]['revisions'][0];
        $this->assertSame($archive->id, $first['archive_event_id']);
        $this->assertSame('scheduled', $first['before']['status']);
        $this->assertSame('postponed', $first['after']['status']);
        $this->assertSame('validated', $payload['fixtures'][0]['state']['status']);
    }

    public function test_attribution_event_can_leave_the_sporting_projection_identical(): void
    {
        $path = base_path('tests/Fixtures/official-results/league-source-v2-singles.json');
        $payload = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $fixture = &$payload['fixtures'][0];
        $fixture['revisions'][] = [
            'id' => 999, 'sequence' => 2, 'manifest_id' => $fixture['revisions'][0]['manifest_id'],
            'event' => 'admin_attribution_changed', 'before' => $fixture['state'], 'after' => $fixture['state'],
            'withdrawal_id' => null, 'archive_event_id' => null, 'report_id' => null,
        ];
        $digest = Json::digest($payload);
        $verified = app(LeagueOfficialSourceV2::class)->decode(Json::encode($payload));
        $this->assertSame($verified['fixtures'][0]['revisions'][1]['before'], $verified['fixtures'][0]['revisions'][1]['after']);
        $this->assertNotSame(self::DIGESTS['singles'], $digest);
    }

    public function test_e6_fails_closed_on_an_incoming_official_participant_from_another_category(): void
    {
        $f = $this->completedLeague('singles');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $foreign = $this->writerFixture(withMatch: false);
        $row = (array) DB::table('category_official_result_participants')->where('official_result_id', $result->id)->first();
        unset($row['id']);
        DB::table('category_official_result_participants')->insert(array_replace($row, [
            'source_entry_id' => $foreign['entries'][0]->id, 'source_player_id' => $foreign['players'][0]->id,
        ]));
        $status = app(LoadLeagueCompetitionSource::class)->read($foreign['category']->id);
        $this->assertSame('technical_failure', $status->status);
    }

    public function test_proven_legacy_annulment_preserves_the_previous_result_without_a_snapshot(): void
    {
        $f = $this->completedLeague('legacy');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $fixture = collect($payload['fixtures'])->sole('outcome', 'legacy_annulled');
        $this->assertSame('validated', $fixture['withdrawal_cause']['previous']['status']);
        $this->assertSame(10, max($fixture['withdrawal_cause']['previous']['home_score'], $fixture['withdrawal_cause']['previous']['away_score']));
        $this->assertNull($fixture['state']['home_score']);
        $this->assertDatabaseMissing('category_official_result_match_snapshots', ['source_game_match_id' => $fixture['id']]);
    }

    public function test_frozen_rules_reconstruct_with_incompatible_current_score_and_points_services(): void
    {
        $f = $this->completedLeague('doubles');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $verifier = app(VerifyLeagueOfficialResult::class);
        $expected = $verifier->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $this->mock(MatchScoreRulesService::class)->shouldReceive('targetScore')->andReturn(99);
        $this->mock(ResolveMatchBasePointsService::class)->shouldReceive('resolve')->andReturn(['home_points' => 80, 'away_points' => 20]);
        $actual = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $this->assertSame($expected, $actual);
        $this->assertSame(12, $actual['rules']['match_target_score']);
        $this->assertSame([2, 1], array_column($actual['classification'], 'points'));
    }

    public function test_dispatch_preserves_existing_v1_bytes_and_never_uses_v1_for_an_expected_v2(): void
    {
        $f = $this->createReadySinglesLeague();
        $source = app(EvaluateLegacyLeagueOfficializationReadinessService::class)->evaluate($f['category'])->source;
        $result = $this->seedHistoricalLeagueResult($f['category'], $this->createActiveAdmin());
        $verify = app(VerifyLeagueOfficialResult::class);
        $old = $verify->verify($result->id, 'league-source-v1', $source)['payload'];
        $oldDigest = app(OfficialResultSourceDigestService::class);
        $this->assertSame('league-source-v1', $old['schema']);
        $this->assertSame($result->source_digest, $oldDigest->hashPayload($old));
        $this->expectException(OfficialResultSourceIntegrityException::class);
        $verify->verify($result->id, LeagueOfficialSourceV2::SCHEMA, $source);
    }

    public static function damagedDocuments(): array
    {
        return array_map(fn ($field) => [$field], ['unknown', 'cohort', 'manifest', 'rules', 'sequence', 'event', 'cause', 'classification']);
    }

    #[DataProvider('damagedDocuments')]
    public function test_self_consistency_checks_reject_semantically_damaged_canonical_documents(string $field): void
    {
        $bytes = file_get_contents(base_path('tests/Fixtures/official-results/league-source-v2-manifested.json'));
        $payload = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $cancelled = array_keys(array_filter($payload['fixtures'], fn ($row) => $row['outcome'] === 'not_played'))[0];
        switch ($field) {
            case 'unknown':
                $payload['fixtures'][0]['unknown'] = true;
                break;
            case 'cohort':
                $payload['participants'][0]['player_id'] = 9999;
                break;
            case 'manifest':
                $payload['provenance']['manifests'][0]['document']['rounds'][0]['order'] = 99;
                break;
            case 'rules':
                $payload['rules']['match_target_score'] = 12;
                break;
            case 'sequence':
                $payload['fixtures'][0]['revisions'][0]['sequence'] = 2;
                break;
            case 'event':
                $payload['fixtures'][0]['revisions'][0]['event'] = 'admin_attribution_changed';
                break;
            case 'cause':
                $payload['fixtures'][$cancelled]['withdrawal_cause']['observation_id'] = 9999;
                break;
            case 'classification':
                $payload['classification'][0]['points'] = 9999;
                break;
        }
        $this->expectException(OfficialResultSourceIntegrityException::class);
        app(LeagueOfficialSourceV2::class)->decode(Json::encode($payload));
    }

    public function test_rechaining_preserves_the_canonical_bytes_of_every_frozen_vector(): void
    {
        foreach (self::DIGESTS as $scenario => $digest) {
            $bytes = file_get_contents(base_path('tests/Fixtures/official-results/league-source-v2-'.$scenario.'.json'));
            $this->assertSame($digest, hash('sha256', $bytes));
            $payload = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($bytes, $this->rechained($payload));
            $this->assertSame($payload, app(LeagueOfficialSourceV2::class)->decode($this->rechained($payload)));
        }
    }

    public static function structurallyDamagedCalendars(): array
    {
        return [
            'order out of range' => ['singles', 'order_99', 'órdenes consecutivos de ronda'],
            'order gap' => ['manifested', 'order_gap', 'órdenes consecutivos de ronda'],
            'extra round with every pair' => ['manifested', 'extra_round', 'número reglamentario de rondas'],
            'one fixture per round with every pair' => ['manifested', 'one_per_round', 'número reglamentario de rondas'],
        ];
    }

    #[DataProvider('structurallyDamagedCalendars')]
    public function test_rechained_vigent_manifest_with_irregular_calendar_is_rejected(string $scenario, string $damage, string $reason): void
    {
        $bytes = file_get_contents(base_path('tests/Fixtures/official-results/league-source-v2-'.$scenario.'.json'));
        $payload = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $payload['provenance']['manifests'][0]['document'] = $this->damageCalendar($payload['provenance']['manifests'][0]['document'], $damage);
        // The vigent manifest and the sporting fixtures share coordinates, including the round.
        $rounds = array_column($payload['provenance']['manifests'][0]['document']['fixtures'], 'round_id', 'id');
        foreach ($payload['fixtures'] as &$fixture) {
            $fixture['round_id'] = $rounds[$fixture['id']];
        }
        unset($fixture);
        $damaged = $this->rechained($payload);
        $this->assertNotSame(self::DIGESTS[$scenario], hash('sha256', $damaged));
        $this->assertSame($damaged, Json::encode(json_decode($damaged, true, flags: JSON_THROW_ON_ERROR)));
        $this->expectException(OfficialResultSourceIntegrityException::class);
        $this->expectExceptionMessage('incoherente: '.$reason.'.');
        app(LeagueOfficialSourceV2::class)->decode($damaged);
    }

    public static function damagedPriorManifests(): array
    {
        return [
            'order out of range' => ['order_99', 'órdenes consecutivos de ronda'],
            'extra round with every pair' => ['extra_round', 'número reglamentario de rondas'],
            'incomplete round' => ['short_round', 'partidos por ronda'],
        ];
    }

    #[DataProvider('damagedPriorManifests')]
    public function test_rechained_prior_manifest_with_irregular_calendar_is_rejected(string $damage, string $reason): void
    {
        $f = $this->completedLeague('regenerated');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $this->assertCount(2, $payload['provenance']['manifests']);
        $vigent = $payload['provenance']['manifests'][1]['digest'];
        $payload['provenance']['manifests'][0]['document'] = $this->damageCalendar($payload['provenance']['manifests'][0]['document'], $damage);
        $damaged = $this->rechained($payload);
        $decoded = json_decode($damaged, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($vigent, $decoded['provenance']['manifests'][1]['digest']);
        $this->assertSame($decoded['provenance']['manifests'][0]['digest'], $decoded['provenance']['manifests'][1]['previous_digest']);
        $this->expectException(OfficialResultSourceIntegrityException::class);
        $this->expectExceptionMessage('incoherente: '.$reason.'.');
        app(LeagueOfficialSourceV2::class)->decode($damaged);
    }

    public function test_odd_cohort_calendar_with_one_bye_per_round_is_issued_and_reconstructed(): void
    {
        $f = $this->completedLeague('odd');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $manifest = $payload['provenance']['manifests'][0]['document'];
        $this->assertCount(3, $manifest['cohort']);
        $this->assertSame([1, 2, 3], array_column($manifest['rounds'], 'order'));
        $this->assertSame([1, 1, 1], array_values(array_count_values(array_column($manifest['fixtures'], 'round_id'))));
        $this->assertCount(3, $payload['classification']);
        $this->assertSame($payload, app(LeagueOfficialSourceV2::class)->decode($this->rechained($payload)));
    }

    public function test_residual_sporting_tie_prevents_emission(): void
    {
        $f = $this->completedLeague('tie');
        $before = $this->snapshot($this->observer());
        $ready = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($f['category']);
        $this->assertSame('sporting_blocker', $ready->status);
        $this->assertFalse($ready->isReady());
        $this->assertSame(['unsupported_ranking_tie'], $ready->reasonCodes());
        $this->assertSame($before, $this->snapshot($this->observer()));
        try {
            app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
            $this->fail('Se emitió una clasificación con empate residual.');
        } catch (LeagueOfficializationNotReadyException $error) {
            $this->assertSame(['unsupported_ranking_tie'], $error->reasonCodes());
        }
        foreach (self::TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    #[DataProvider('tooFewEligible')]
    public function test_zero_or_one_eligible_cannot_be_officialized_even_with_a_verified_calendar(int $eligible): void
    {
        $f = $this->completedLeague('singles');
        $this->confirmWithdrawal($f);
        if ($eligible === 0) {
            $f['entries'][0] = $f['entries'][1];
            $this->confirmWithdrawal($f);
        }

        $before = $this->snapshot($this->observer());
        $ready = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($f['category']);
        $this->assertSame('sporting_blocker', $ready->status);
        $this->assertSame([['code' => 'insufficient_eligible_entries', 'context' => ['eligible_entries' => $eligible]]], $ready->safeIssues());
        $this->assertSame($before, $this->snapshot($this->observer()));

        try {
            app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
            $this->fail('Se emitió una Liga por debajo del mínimo.');
        } catch (LeagueOfficializationNotReadyException $error) {
            $this->assertSame($ready->safeIssues(), $error->safeIssues());
        }
        $this->assertSame($before, $this->snapshot($this->observer()));
    }

    public static function tooFewEligible(): array
    {
        return [[0], [1]];
    }

    public function test_public_and_admin_read_ordinal_one_from_v2_with_historical_identity_and_only_e_in_ranking(): void
    {
        $f = $this->completedLeague('manifested');
        $category = $f['category'];
        $category->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->championship->season->forceFill(['is_public' => true])->save();
        config(['public_identity.authorization_enabled' => true]);
        $f['players'][1]->update(['birth_date' => '2013-01-01', 'nickname' => 'Menor sin autorización']);
        $f['players'][2]->update(['birth_date' => '2013-01-01', 'nickname' => 'Alias público acreditado']);
        PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $f['players'][2]->id, 'mode' => 'alias']);
        $f['players'][0]->update(['nickname' => 'Alias del retirado']);
        $f['players'][3]->update(['birth_date' => '1990-01-01', 'nickname' => 'Alias adulto congelado']);

        $this->actingAs($f['admin'])->post(route('admin.categories.official-results.league.officialize', $category))
            ->assertRedirect(route('admin.categories.show', $category))
            ->assertSessionHas('success', 'Liga oficializada correctamente como v1.');
        $result = CategoryOfficialResult::query()->league()->sole();
        $frozen = $result->leagueRows->sortBy('position')->values()->map(fn ($row) => $row->only([
            'position', 'entry_type', 'public_display_name', 'played', 'wins', 'losses', 'points', 'games_for', 'games_against', 'games_diff',
        ]))->all();
        $this->assertContains('Participante', array_column($frozen, 'public_display_name'));
        $this->assertContains('Alias público acreditado', array_column($frozen, 'public_display_name'));
        $this->assertContains('Alias adulto congelado', array_column($frozen, 'public_display_name'));
        $this->assertCount(3, $frozen);

        $url = '/api/v1/categories/'.$category->id.'/official-results';
        $envelope = fn (array $ranking): array => ['message' => null, 'data' => [
            'league' => ['version' => 1, 'officialized_at' => $result->officialized_at->toISOString(), 'ranking' => $ranking],
            'cup' => null,
        ]];
        $this->getJson($url)->assertOk()->assertExactJson($envelope($frozen));

        // G0.5b-FIX H01: an adult keeps the historical identity; a minor's frozen
        // alias is published only while the effective authorization still yields
        // it, and the newer alias never replaces it.
        $f['players'][3]->update(['nickname' => 'Alias adulto posterior']);
        $f['players'][2]->update(['nickname' => 'Alias vivo actualizado']);
        $gated = array_map(fn (array $row): array => $row['public_display_name'] === 'Alias público acreditado'
            ? ['public_display_name' => 'Participante'] + $row : $row, $frozen);
        $this->getJson($url)->assertOk()->assertExactJson($envelope($gated))
            ->assertDontSee('Alias vivo actualizado')->assertDontSee('Alias adulto posterior');
        $this->assertSame($frozen, $result->fresh()->leagueRows->sortBy('position')->values()->map(fn ($row) => $row->only(array_keys($frozen[0])))->all());
        $this->get(route('admin.categories.official-results.show', [$category, $result]))
            ->assertOk()->assertSee('league-source-v2')->assertSee($result->source_digest);
        $category->championship->season->forceFill(['is_public' => false])->save();
        $this->getJson($url)->assertNotFound();
    }

    public function test_concurrent_writer_waits_on_the_loader_lock_until_the_full_version_commits(): void
    {
        $f = $this->completedLeague('singles');
        $category = $f['category']->id;
        $writer = ['operation' => 'officialize', 'category' => $category, 'user' => $f['admin']->id];
        [$first, $second, $before, $after, $wait] = $this->race($writer + [
            'barriers' => [['contains' => 'insert into `category_official_result_sources`', 'for_update' => false]],
        ], $writer, 'categories', 'categories', $category);
        $this->assertSame('READ COMMITTED', $wait[0]['blocker_isolation']);
        $this->assertSame('READ COMMITTED', $wait[0]['requester_isolation']);
        $this->assertSame('ok', $first['status']);
        $this->assertSame(1, $first['commits']);
        $this->assertSame(LeagueAlreadyOfficialException::class, $second['class']);
        $this->assertSame(0, $second['commits']);
        $this->assertSame(1, $second['rollbacks']);
        foreach (self::TABLES as $table) {
            $this->assertSame([], $before[$table]);
            $this->assertNotEmpty($after[$table]);
        }
        $this->assertSame(end($first['snapshots']), $after);
        $this->assertDatabaseCount('category_official_results', 1);
        app(VerifyLeagueOfficialResult::class)->verify($after['category_official_results'][0]['id'], LeagueOfficialSourceV2::SCHEMA);
    }

    public function test_direct_deletion_reevaluates_the_official_guard_after_waiting_for_emission(): void
    {
        $f = $this->completedLeague('singles');
        $category = $f['category']->id;
        [$first, $second, $before, $after, $wait] = $this->race([
            'operation' => 'officialize', 'category' => $category, 'user' => $f['admin']->id,
            'barriers' => [['contains' => 'insert into `category_official_result_sources`', 'for_update' => false]],
        ], [
            'operation' => 'delete', 'kind' => 'category', 'root' => $category, 'http' => 'service',
        ], 'categories', 'categories', $category);
        $this->assertSame('READ COMMITTED', $wait[0]['blocker_isolation']);
        $this->assertSame('READ COMMITTED', $wait[0]['requester_isolation']);
        $this->assertSame(1, $first['begins']);
        $this->assertSame(1, $first['commits']);
        $this->assertSame(1, $second['begins']);
        $this->assertSame(OfficialResultMutationBlockedException::class, $second['class']);
        $this->assertSame(1, $second['rollbacks']);
        $this->assertSame(end($first['snapshots']), $after);
        $this->assertSame($before['categories'], $after['categories']);
        app(VerifyLeagueOfficialResult::class)->verify($after['category_official_results'][0]['id'], LeagueOfficialSourceV2::SCHEMA);
    }

    #[DataProvider('withdrawalOrders')]
    public function test_emission_serializes_with_accredited_withdrawal(bool $emitFirst): void
    {
        $f = $this->completedLeague('odd');
        $category = $f['category']->id;
        $emit = ['operation' => 'officialize', 'category' => $category, 'user' => $f['admin']->id];
        $withdraw = ['operation' => 'withdraw', 'withdrawal' => $this->withdrawalPayload($f)];
        [$first, $second, $before, $after, $wait] = $this->race(
            $emitFirst ? $emit : $withdraw, $emitFirst ? $withdraw : $emit, 'categories', 'categories', $category,
        );
        [$issued, $withdrawn] = $emitFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('READ COMMITTED', $wait[0]['requester_isolation']);
        $this->assertSame('READ COMMITTED', $wait[0]['blocker_isolation']);
        $this->assertSame('ok', $issued['status']);
        $this->assertSame([1, 0], [$issued['commits'], $issued['rollbacks']]);
        $this->assertSame($emitFirst ? 'exception' : 'ok', $withdrawn['status']);
        $this->assertSame($emitFirst ? OfficialResultMutationBlockedException::class : null, $withdrawn['class'] ?? null);
        $this->assertSame($emitFirst ? [0, 1] : [1, 0], [$withdrawn['commits'], $withdrawn['rollbacks']]);
        $this->assertCount($emitFirst ? 0 : 1, $after['category_entry_withdrawal_observations']);
        $this->assertSame($before['game_matches'], $after['game_matches']);
        $this->assertCount(3, $after['category_official_result_match_snapshots']);
        $this->assertCount($emitFirst ? 3 : 2, $after['category_official_league_rows']);
        $this->assertCount(3, $after['category_official_result_participants']);
        $this->assertSame(end($issued['snapshots']), $after);
    }

    public static function withdrawalOrders(): array
    {
        return ['emit-first' => [true], 'withdraw-first' => [false]];
    }

    #[DataProvider('sourceDamage')]
    public function test_emission_rejects_manifest_or_revision_evidence_that_disagrees_with_the_live_fixture(string $damage): void
    {
        $f = $this->completedLeague('singles');
        match ($damage) {
            'manifest' => DB::table('league_generation_manifests')->update(['manifest_payload' => '{}']),
            'revision' => DB::table('game_match_result_revisions')->delete(),
            'round' => DB::table('rounds')->update(['stage' => null]),
        };
        $before = $this->snapshot($this->observer());
        $ready = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($f['category']);
        $this->assertSame('technical_failure', $ready->status);
        $this->assertFalse($ready->isReady());
        try {
            app(OfficializeLeagueResultService::class)->officialize($f['category'], $f['admin']);
            $this->fail('Se emitió una fuente incoherente.');
        } catch (OfficialResultSourceIntegrityException) {
            $this->assertSame($before, $this->snapshot($this->observer()));
        }
    }

    public static function sourceDamage(): array
    {
        return [['manifest'], ['revision'], ['round']];
    }

    public static function writes(): array
    {
        return array_map(fn ($t) => [$t], [...self::TABLES, 'final_verification']);
    }

    #[DataProvider('writes')]
    public function test_failure_at_each_write_boundary_rolls_back_whole_evidence(string $step): void
    {
        $f = $this->completedLeague('singles');
        $pdo = new AncestorConcurrencyPdo;
        $db = DB::connection();
        $db->setPdo($pdo)->setReadPdo($pdo);
        $fault = new RuntimeException('Fallo de prueba en '.$step);
        $inserted = false;
        $pdo->afterStatement = static function (string $sql) use ($pdo, $fault, $step, &$inserted): void {
            if ($step === 'final_verification' && $inserted && str_contains($sql, 'from `category_official_result_sources`')) {
                $pdo->afterStatement = null;
                $pdo->exec('UPDATE category_official_league_rows SET points = points + 1');

                return;
            }
            if ($step === 'final_verification' && str_starts_with($sql, 'insert into `category_official_result_match_snapshots`')) {
                $inserted = true;
            }
            if (str_starts_with($sql, 'insert into `'.$step.'`')) {
                throw $fault;
            }
        };
        try {
            app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
            $this->fail('Se confirmó una versión parcial.');
        } catch (Throwable $failure) {
            $containsFault = false;
            for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
                $containsFault = $containsFault || $cause === $fault || $cause instanceof OfficialResultSourceIntegrityException;
            }
            $this->assertTrue($containsFault, $failure->getMessage());
        } finally {
            $pdo->afterStatement = null;
        }
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertFalse($pdo->inTransaction());
        foreach (self::TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        $this->assertSame(1, $result->version);
    }

    public static function corruptions(): array
    {
        return [
            'missing' => ['category_official_result_sources', null],
            'participant' => ['category_official_result_participants', null],
            'ranking' => ['category_official_league_rows', ['points' => 999]],
            'snapshot' => ['category_official_result_match_snapshots', ['home_score' => 999]],
            'root' => ['category_official_results', ['source_digest' => str_repeat('0', 64)]],
        ];
    }

    #[DataProvider('corruptions')]
    public function test_historical_verification_rejects_missing_or_discordant_projections(string $table, ?array $change): void
    {
        $f = $this->completedLeague('singles');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        if ($change === null) {
            DB::table($table)->truncate(); // Simulate privileged removal in the isolated database.
        } else {
            DB::table($table)->update($change);
        }
        $category = $f['category'];
        $category->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->championship->season->forceFill(['is_public' => true])->save();
        $before = $this->snapshot($this->observer());

        $this->getJson('/api/v1/categories/'.$category->id.'/official-results')->assertStatus(500)
            ->assertExactJson(['message' => 'No se ha podido obtener el resultado oficial.', 'data' => null]);
        $this->actingAs($f['admin'])->get(route('admin.categories.official-results.show', [$category, $result]))
            ->assertRedirect(route('admin.categories.show', $category));
        $this->post(route('admin.categories.official-results.reopen', [$category, $result]), ['reason' => 'Rechazada'])
            ->assertRedirect(route('admin.categories.show', $category))
            ->assertSessionHas('error', 'No se ha podido completar la operación porque el histórico oficial es incoherente.');
        $this->assertSame('technical_failure', app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($category)->status);
        $this->assertSame($before, $this->snapshot($this->observer()));
        $this->expectException(OfficialResultSourceIntegrityException::class);
        app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA);
    }

    public function test_reopening_rolls_back_if_an_issued_projection_changes_inside_its_root(): void
    {
        $f = $this->completedLeague('singles');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category'], $f['admin']);
        $before = $this->snapshot($this->observer());
        $pdo = new AncestorConcurrencyPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $pdo->afterStatement = static function (string $sql) use ($pdo): void {
            if (str_starts_with($sql, 'update `category_official_results`')) {
                $pdo->exec('UPDATE category_official_league_rows SET points = points + 1');
            }
        };
        try {
            app(ReopenLeagueResultService::class)->reopen($f['category'], $f['admin'], 'Fallo controlado', $result);
            $this->fail('Se confirmó una reapertura que alteró la clasificación.');
        } catch (OfficialResultSourceIntegrityException) {
            $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        }
        $this->assertSame($before, $this->snapshot($this->observer()));
    }

    public function test_triggers_fk_and_e6_preserve_evidence_after_reopening(): void
    {
        $f = $this->completedLeague('singles');
        $result = app(OfficializeLeagueResultService::class)->officialize($f['category']->id, $f['admin']);
        app(ReopenLeagueResultService::class)->reopen($f['category']->id, $f['admin'], 'Preservar histórico');
        foreach (array_slice(self::TABLES, 1, 2) as $table) {
            foreach ([fn () => DB::table($table)->delete(), fn () => DB::table($table)->update(['recorded_at' => now()])] as $write) {
                try {
                    $write();
                    $this->fail('El trigger permitió cambiar la evidencia emitida.');
                } catch (QueryException $error) {
                    $this->assertSame('45000', $error->errorInfo[0]);
                }
            }
        }
        try {
            DB::table('category_official_results')->where('id', $result->id)->delete();
            $this->fail('La FK permitió eliminar la raíz.');
        } catch (QueryException $error) {
            $this->assertSame(1451, $error->errorInfo[1]);
        }
        $deletion = app(OfficialResultProtectedDeletionService::class);
        foreach ([
            fn () => $deletion->deleteCategory($f['category']),
            fn () => $deletion->deleteChampionship($f['category']->championship),
            fn () => $deletion->deleteSeason($f['category']->championship->season),
        ] as $remove) {
            try {
                $remove();
                $this->fail('E6 permitió borrar historia oficial.');
            } catch (\DomainException $error) {
                $this->assertContains($error::class, [CategoryDeletionConflictException::class, OfficialResultHistoryDeletionBlockedException::class]);
            }
        }
        $this->assertDatabaseHas('category_official_results', ['id' => $result->id, 'status' => 'reopened']);
    }

    private function completedLeague(string $scenario): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 12:00:00', 'Europe/Madrid'));
        // Laravel draws one global UUID per notification sent, which would shift this frozen sequence.
        $this->app->instance(NotificationDispatcher::class, Mockery::mock(NotificationDispatcher::class)->shouldIgnoreMissing());
        $counter = 0;
        Str::createUuidsUsing(static function () use (&$counter) {
            return Uuid::fromString(sprintf('10000000-0000-4000-8000-%012d', ++$counter));
        });
        try {
            $f = $this->writerFixture($scenario === 'doubles' ? 'doubles' : 'singles', false);
            $category = $f['category'];
            Venue::factory()->create(['court_number' => 3]);
            if (in_array($scenario, ['singles', 'doubles', 'precalendar', 'tie', 'reports', 'direct', 'dispute', 'archive', 'odd'], true)) {
                $prune = in_array($scenario, ['precalendar', 'tie', 'odd'], true) ? [3] : [2, 3];
                foreach ($prune as $index) {
                    $f['entries'][$index]->delete();
                }
            }
            if ($scenario === 'precalendar') {
                DB::transaction(fn () => app(LeagueProvenance::class)->establish($category->id, $category->championship_id,
                    'singles', 'empty_instrumented', $f['admin']));
                $this->confirmWithdrawal($f);
            }
            $generator = app(GenerateLeagueScheduleService::class);
            $generator->generate($category->championship);
            if ($scenario === 'regenerated') {
                $generator->generate($category->championship);
            }
            if ($scenario === 'archive') {
                $archive = app(CategoryArchiveService::class);
                foreach (['archived', 'reactivated'] as $action) {
                    $preview = $archive->preview($category->fresh(), $action, $f['admin']);
                    $archive->confirm($category->fresh(), $action, $f['admin'], 'Archivo de prueba v2', $preview['digest']);
                }
            }
            $retired = $f['entries'][0]->id;
            $alsoRetired = $f['entries'][1]->id;
            $genuine = false;
            $legacy = [];
            foreach (GameMatch::orderBy('id')->get() as $match) {
                if (in_array($scenario, ['direct', 'dispute'], true)) {
                    $reports = app(MatchResultReportService::class);
                    $reports->submitReport($match, $match->homeEntry->player->user, 10, 8, confirmed: true);
                    if ($scenario === 'dispute') {
                        $reports->disputeResult($match, $match->awayEntry->player->user, 8, 10);
                        app(MatchResultService::class)->resolveConflict($match->fresh(), 8, 10, $f['admin'],
                            writePrecondition: AdministrativeMatchPrecondition::for($match));
                    }

                    continue;
                }
                if ($scenario === 'reports') {
                    LegacyResultFlow::report($match, $match->homeEntry->player->user, 10, 8);
                    LegacyResultFlow::report($match->fresh(), $match->awayEntry->player->user, 10, 8);

                    continue;
                }
                if (in_array($scenario, ['manifested', 'legacy'], true) && in_array($retired, [$match->home_entry_id, $match->away_entry_id], true)) {
                    if ($genuine) {
                        continue;
                    }
                    $genuine = true;
                    if ($scenario === 'legacy') {
                        $legacy[] = $match->id;
                    }
                }
                if ($scenario === 'both' && array_intersect([$retired, $alsoRetired], [$match->home_entry_id, $match->away_entry_id]) !== []) {
                    continue;
                }
                $service = app(MatchResultService::class);
                $score = $service->getTargetScore($match);
                $homeWins = $match->home_entry_id < $match->away_entry_id;
                $loser = 8;
                if ($scenario === 'tie') {
                    $homeWins = ($match->home_entry_id % 3) + 1 === $match->away_entry_id;
                    $loser = 0;
                }
                $service->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
                    'validated', $homeWins ? $score : $loser, $homeWins ? $loser : $score, $f['admin'], AdministrativeMatchPrecondition::for($match));
            }
            if (in_array($scenario, ['manifested', 'legacy'], true)) {
                $this->confirmWithdrawal($f, $legacy);
            }
            if ($scenario === 'both') {
                $this->confirmWithdrawal($f);
                $f['entries'][0] = $f['entries'][1];
                $this->confirmWithdrawal($f);
            }
            $ready = app(LoadLeagueCompetitionSource::class)->read($category->id);
            $this->assertSame('ready', $ready->status, json_encode($ready->diagnostics));

            return $f;
        } finally {
            Str::createUuidsNormally();
        }
    }

    private function confirmWithdrawal(array $fixture, array $legacy = []): void
    {
        $command = $this->withdrawalPayload($fixture, $legacy);
        $command['actor'] = $fixture['admin'];
        app(CategoryEntryWithdrawalService::class)->confirm(...$command);
    }

    /** Recompute every manifest digest and link so only the calendar semantics can reject the document. */
    private function rechained(array $payload): string
    {
        $previous = null;
        foreach ($payload['provenance']['manifests'] as &$manifest) {
            $manifest['previous_digest'] = $previous;
            $manifest['digest'] = Json::digest($manifest['document']);
            $previous = $manifest['digest'];
        }
        unset($manifest);

        return Json::encode($payload);
    }

    /** Damage the calendar structure while keeping pairs, membership and per-round slots coherent. */
    private function damageCalendar(array $document, string $damage): array
    {
        $round = fn (int $id, int $order) => ['id' => $id, 'order' => $order, 'phase' => 'league', 'stage' => 'matchday', 'type' => 'league'];
        $last = array_key_last($document['rounds']);
        $lastId = $document['rounds'][$last]['id'];
        switch ($damage) {
            case 'order_99':
                $document['rounds'][$last]['order'] = 99;
                break;
            case 'order_gap':
                $document['rounds'][$last]['order']++;
                break;
            case 'extra_round':
                // Move the last fixture of the last round to a new consecutive round: every pair survives.
                $document['rounds'][] = $round($lastId + 1, count($document['rounds']) + 1);
                $moved = array_key_last(array_filter($document['fixtures'], fn ($fixture) => $fixture['round_id'] === $lastId));
                $document['fixtures'][$moved]['round_id'] = $lastId + 1;
                break;
            case 'one_per_round':
                $first = $document['rounds'][0]['id'];
                $document['rounds'] = [];
                foreach ($document['fixtures'] as $index => $fixture) {
                    $document['rounds'][] = $round($first + $index, $index + 1);
                    $document['fixtures'][$index]['round_id'] = $first + $index;
                }
                break;
            case 'short_round':
                $removed = array_key_last(array_filter($document['fixtures'], fn ($fixture) => $fixture['round_id'] === $lastId));
                unset($document['fixtures'][$removed]);
                $document['fixtures'] = array_values($document['fixtures']);
                break;
        }

        return $document;
    }

    private function allKeys(array $values): array
    {
        $keys = array_keys($values);
        foreach ($values as $value) {
            if (is_array($value)) {
                array_push($keys, ...$this->allKeys($value));
            }
        }

        return $keys;
    }
}
