<?php

namespace Tests\Feature;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CupAlreadyOfficialException;
use App\Exceptions\CupOfficializationNotReadyException;
use App\Exceptions\NoCurrentCupOfficialResultException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\GameMatch;
use App\Models\User;
use App\Models\Venue;
use App\Services\CategoryArchiveService;
use App\Services\CupCompetition\CupOfficialSchemaResolver;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\CupCompetition\EvaluateCupOfficializationReadinessV2;
use App\Services\CupCompetition\PersistCupOfficialResultV2;
use App\Services\CupCompetition\ReopenCupOfficialResultV2;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\GenerateCupService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use App\Services\OfficializeCupResultService;
use App\Services\ReopenCupResultService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;
use Throwable;

class CupOfficialResultV2Test extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialCupFixture;
    use DatabaseTruncation;

    private const DIGESTS = [
        'played' => 'c65a90426f44cb5f05e99859f8c06c385c634b17080c38a8d49c120a90b33d8c',
        'renunciation' => 'b4fbc74299bca7244ffaef706c77a47fb7b31794e400e4ec7fa75eeb884569d7',
        'semi' => '989e12cc1e918f7b56d05cab199ed690ddfafa2fc2a59e3f9c46391027306da8',
        'later' => '9a1464ca3340d8a7d4187fce27c0fd6e91bfa10b021192ec371259c2a28fcf3f',
    ];

    private const AGGREGATE = ['category_official_results', 'cup_official_sources', 'cup_official_participants',
        'category_official_result_match_snapshots', 'category_official_cup_winners', 'category_official_league_rows'];

    private const LEAGUE = ['category_official_result_sources', 'category_official_result_participants', 'category_official_league_rows',
        'league_category_geneses', 'league_generation_manifests', 'cup_draw_sources', 'cup_renunciations', 'cup_withdrawals',
        'cup_withdrawal_resolutions', 'game_match_result_revisions'];

    public static function vectors(): array
    {
        return [
            'singles' => [false, 'played', 4, ['played', 'played', 'played', 'played'], 4],
            'renunciation' => [false, 'renunciation', 5, ['played', 'played', 'played', 'played'], 4],
            'semi withdrawal' => [false, 'semi', 4, ['played', 'played', 'walkover', 'walkover'], 2],
            'doubles with final and third-place withdrawals' => [true, 'later', 4, ['walkover', 'walkover', 'walkover', 'walkover'], 2],
        ];
    }

    #[DataProvider('vectors')]
    public function test_writer_emits_each_frozen_vector_as_a_verified_first_version(bool $doubles, string $scenario, int $count, array $sources, int $snapshots): void
    {
        try {
            [$category, $admin] = $this->vectorScenario($doubles, $scenario, $count);
            $leagueRoot = (array) DB::table('category_official_results')->where('competition_part', 'league')->sole();
            $league = $this->rows(self::LEAGUE);
            $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);

            $this->assertSame([1, 'official', 'cup'], [$result->version, $result->status->value, $result->competition_part->value]);
            $source = (array) DB::table('cup_official_sources')->where('official_result_id', $result->id)->sole();
            $this->assertSame(file_get_contents(base_path('tests/Fixtures/official-results/cup-source-v2-'.$scenario.'.json')), $source['canonical_payload']);
            $this->assertSame(self::DIGESTS[$scenario], $result->source_digest);
            $this->assertSame([1, $category->id, $admin->id], [$source['official_version'], $source['category_id'], $source['actor_user_id']]);

            $verifier = app(VerifyCupOfficialResult::class);
            DB::enableQueryLog();
            try {
                $verified = $verifier->verify($result->id);
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            foreach ($queries as $query) {
                $this->assertDoesNotMatchRegularExpression('/`(?:categories|category_entries|game_matches|rounds|players|teams|team_members|users|match_result_reports|public_identity_authorizations)`/', $query['query']);
            }
            $this->assertSame([1, 2, 3, 4], array_column($verified['participants'], 'final_position'));
            $this->assertSame($sources, array_column($verified['participants'], 'position_source'));
            $this->assertSame(array_column($verified['payload']['positions'], 'entry_id'), array_column($verified['participants'], 'source_entry_id'));
            $this->assertCount($snapshots, $verified['match_snapshots']);
            foreach ($verified['payload']['positions'] as $position) {
                // A resolution never becomes a score: only genuine results carry snapshots.
                $this->assertSame($position['source'] === 'played',
                    in_array($position['match_id'], array_column($verified['match_snapshots'], 'source_game_match_id'), true));
            }
            $coordinates = $verified['coordinates'];
            $this->assertSame(['semifinal', 'final', 'third_place'], array_column($coordinates['rounds'], 'stage'));
            $this->assertSame([$category->id, $category->id, $category->id], array_column($coordinates['rounds'], 'category_id'));
            $this->assertSame($coordinates['draw']['semifinal_round_id'], $coordinates['rounds'][0]['id']);
            $this->assertSame(['category_id' => $category->id, 'competition_part' => 'cup', 'id' => $result->id, 'version' => 1],
                $coordinates['official_result']);
            $this->assertSame(['approved'], array_values(array_unique(array_column($coordinates['participants'], 'status'))));
            $this->assertSame(CupOfficialSchemaResolver::V2, app(CupOfficialSchemaResolver::class)->resolve($result->id));
            $this->assertSame($verified, $verifier->verifyStored($result->id));
            $this->assertDatabaseMissing('category_official_cup_winners', ['official_result_id' => $result->id]);
            $this->assertSame($league, $this->rows(self::LEAGUE));
            $this->assertEquals($leagueRoot, (array) DB::table('category_official_results')->where('id', $leagueRoot['id'])->sole());
            $this->assertSame('cup_already_official', app(EvaluateCupOfficializationReadinessV2::class)->evaluate($category->id)->status);
        } finally {
            Str::createUuidsNormally();
            $this->travelBack();
        }
    }

    public function test_reopen_and_reofficialization_keep_the_first_version_reconstructible_byte_for_byte(): void
    {
        [$category, $admin, $first, , , $third] = $this->resolvedCup();
        $writer = app(PersistCupOfficialResultV2::class);
        $verifier = app(VerifyCupOfficialResult::class);
        $original = $writer->persist($category->id, $admin);
        $frozen = $this->versionRows($original->id);
        $verifiedOriginal = $verifier->verify($original->id);
        $league = $this->rows(self::LEAGUE);

        // Alias changes after emission never reach the issued identities.
        $first->homeEntry->player->update(['nickname' => 'Alias posterior a la emisión']);
        $this->assertSame($verifiedOriginal, $verifier->verify($original->id));

        $this->expectBlocked(fn () => $this->cupResult($category, $third->fresh(), $admin, 'scheduled'));
        $this->assertInstanceOf(OfficialResultSourceIntegrityException::class, $this->failure(fn () => app(ReopenCupResultService::class)
            ->reopen($category, $admin, 'Recorrido v1', $original->id)));
        $this->assertInstanceOf(OfficialResultConcurrencyConflictException::class, $this->failure(fn () => app(ReopenCupOfficialResultV2::class)
            ->reopen($category, $admin, 'Versión esperada distinta', $original->id + 100)));
        $reopened = app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Corrección del tercer puesto', $original->id);
        $this->assertSame('reopened', $reopened->status->value);
        $this->assertInstanceOf(NoCurrentCupOfficialResultException::class, $this->failure(fn () => app(ReopenCupOfficialResultV2::class)
            ->reopen($category, $admin, 'Segunda reapertura')));
        $this->assertSame($this->withoutLifecycle($frozen), $this->withoutLifecycle($this->versionRows($original->id)));
        $this->assertSame($league, $this->rows(self::LEAGUE));
        $this->assertSame('reopened', $verifier->verify($original->id)['root']['status']);
        // Reopening never reopens a sporting frontier: no new withdrawal can be read as prior to the official version.
        $this->assertContains('cup_official_history', app(CupWithdrawalService::class)->availability($category->id)['blockers']);

        // A legitimate genuine correction appends revisions without touching the first version.
        app(MatchResultService::class)->updateFromAdmin($third->fresh(), $category->id,
            CarbonImmutable::parse($third->getRawOriginal('scheduled_date')), $third->venue_id, 'validated', 10, 7, $admin,
            app(MatchWritePrecondition::class)->token($third->fresh(), false));
        $this->assertSame('ready', app(EvaluateCupOfficializationReadinessV2::class)->evaluate($category->id)->status);
        $second = $writer->persist($category->id, $admin);
        $this->assertSame(2, $second->version);
        $this->assertNotSame($original->source_digest, $second->source_digest);
        $this->assertSame($this->withoutLifecycle($frozen), $this->withoutLifecycle($this->versionRows($original->id)));
        $again = $verifier->verify($original->id);
        $this->assertSame($verifiedOriginal['payload'], $again['payload']);
        $this->assertSame($verifiedOriginal['participants'], $again['participants']);
        $this->assertSame($verifiedOriginal['match_snapshots'], $again['match_snapshots']);
        $latest = $verifier->verify($second->id);
        // The correction appends one revision; every previous revision and all other league evidence stay byte-identical.
        $revisions = $this->rows(self::LEAGUE)['game_match_result_revisions'];
        $this->assertSame($league['game_match_result_revisions'], array_slice($revisions, 0, count($league['game_match_result_revisions'])));
        $this->assertCount(count($league['game_match_result_revisions']) + 1, $revisions);
        $league['game_match_result_revisions'] = $revisions;
        $corrected = array_column($latest['match_snapshots'], null, 'source_game_match_id')[$third->id];
        $this->assertSame([10, 7], [$corrected['home_score'], $corrected['away_score']]);
        $this->assertSame(2, $latest['coordinates']['official_result']['version']);
        $this->assertSame($league, $this->rows(self::LEAGUE));

        // A further reopening and emission still verify the whole contiguous history.
        app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Tercera versión', $second->id);
        $this->assertSame(3, $writer->persist($category->id, $admin)->version);
        $this->assertSame($verifiedOriginal['payload'], $verifier->verify($original->id)['payload']);
    }

    public function test_cup_v2_protects_all_four_fixtures_while_current_and_archive_preserves_it(): void
    {
        [$category, $admin, $first, $second, $final, $third] = $this->resolvedCup();
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        foreach ([$first, $second, $final, $third] as $match) {
            $this->expectBlocked(fn () => $this->cupResult($category, $match->fresh(), $admin, 'scheduled'));
        }
        $this->expectBlocked(fn () => app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category));
        $this->expectBlocked(fn () => app(GenerateCupService::class)->deleteCup($category));
        $this->expectBlocked(fn () => app(MatchResultReportService::class)->submitReport($third->fresh(), User::findOrFail($third->homeEntry->player->user_id), 10, 4));
        $this->assertContains('cup_already_official', app(CupWithdrawalService::class)->availability($category->id)['blockers']);

        $archive = app(CategoryArchiveService::class);
        $preview = $archive->preview($category, 'archived', $admin);
        $archive->confirm($category, 'archived', $admin, 'Archivo con Copa v2 oficial', $preview['digest']);
        $this->assertSame($result->source_digest, app(VerifyCupOfficialResult::class)->verify($result->id)['root']['source_digest']);
        $this->assertSame('archived_category', app(EvaluateCupOfficializationReadinessV2::class)->evaluate($category->id)->status);
        $this->assertInstanceOf(CategoryArchivedException::class,
            $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin)));
        $this->assertInstanceOf(CategoryArchivedException::class, $this->failure(fn () => app(ReopenCupOfficialResultV2::class)
            ->reopen($category, $admin, 'Categoría archivada')));
        $reactivate = $archive->preview($category->fresh(), 'reactivated', $admin);
        $archive->confirm($category->fresh(), 'reactivated', $admin, 'Reactivación', $reactivate['digest']);

        app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Liberar el tercer puesto');
        $this->cupResult($category, $third->fresh(), $admin, 'scheduled');
        $this->assertSame('scheduled', $third->fresh()->status->value);
    }

    public function test_a_disputed_direct_result_reaches_the_emitted_and_verified_cup_v2(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        // The rival's version wins the semifinal, so the dispute decides who reaches the final.
        $this->disputeAndResolve($first, $admin, [10, 4], [4, 10], [4, 10]);
        $this->assertSame($first->away_entry_id, $first->fresh()->winner_entry_id);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->assertContains($first->away_entry_id, [$final->home_entry_id, $final->away_entry_id]);
        $this->assertContains($first->home_entry_id, [$third->home_entry_id, $third->away_entry_id]);
        $this->cupResult($category, $third, $admin);

        // An open dispute blocks the emission. The administrator then sets a third score.
        $this->disputeAndResolve($final, $admin, [10, 3], [3, 10], [10, 8],
            fn () => $this->assertInstanceOf(CupOfficializationNotReadyException::class,
                $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin))));

        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $this->assertSame([1, 'official'], [$result->version, $result->status->value]);
        $verified = app(VerifyCupOfficialResult::class)->verify($result->id);
        $this->assertSame($result->source_digest, $verified['root']['source_digest']);
        $snapshots = array_column($verified['match_snapshots'], null, 'source_game_match_id');
        foreach ([[$first, 4, 10], [$final, 10, 8]] as [$match, $home, $away]) {
            $this->assertSame([$home, $away], [$snapshots[$match->id]['home_score'], $snapshots[$match->id]['away_score']]);
            $revisions = DB::table('game_match_result_revisions')->where('game_match_id', $match->id)->orderBy('revision_sequence')->get();
            $this->assertSame(['report_submitted', 'reports_disagreed', 'conflict_resolved'], $revisions->pluck('event_kind')->all());
            $issued = collect($verified['payload']['fixtures'])->first(
                fn (array $fixture): bool => array_column($fixture['revisions'], 'digest') === $revisions->pluck('revision_digest')->all());
            $this->assertNotNull($issued, 'La fuente oficial conserva la cadena completa.');
            $this->assertSame(['conflict', 'conflict'], array_column($issued['state']['reports'], 'status'));
            $this->assertSame($admin->id, $issued['state']['validated_by']);
        }
        $champion = collect($this->rows(['cup_official_participants'])['cup_official_participants'])->firstWhere('final_position', 1);
        $this->assertSame($final->homeEntry->player_id, (int) $champion['source_player_id']);
    }

    public function test_third_place_dispute_keeps_v1_semantics_and_is_rejected_under_current_v2(): void
    {
        // Copa v1: the third place is outside the official version, which stays intact.
        $legacyCategory = $this->createReadySinglesCup()['category'];
        $legacyAdmin = $this->createActiveAdmin();
        [$legacyThird] = $this->cupFixtures($legacyCategory, 'third_place');
        [$legacyFinal] = $this->cupFixtures($legacyCategory, 'final');
        app(MatchResultReportService::class)->submitReport($legacyThird, $this->sideUser($legacyThird, 'home'), 10, 4, confirmed: true);
        $legacy = app(OfficializeCupResultService::class)->officialize($legacyCategory, $legacyAdmin);
        $this->assertSame(CupOfficialSchemaResolver::V1, app(CupOfficialSchemaResolver::class)->resolve($legacy->id));
        $official = $this->rows(self::AGGREGATE);
        $this->assertDispute($legacyThird, true)->assertOk()->assertJsonPath('data.match.status', 'under_review');
        app(MatchResultService::class)->resolveConflict($legacyThird->fresh(), 4, 10, $legacyAdmin,
            writePrecondition: app(MatchWritePrecondition::class)->token($legacyThird->fresh(), false));
        $this->assertSame(['validated', 4, 10], [$legacyThird->fresh()->status->value, $legacyThird->fresh()->home_score, $legacyThird->fresh()->away_score]);
        $this->assertSame($official, $this->rows(self::AGGREGATE));
        // The decisive fixtures of v1 remain protected.
        $this->assertDispute($legacyFinal, false)->assertConflict();

        // Copa v2: the third place belongs to the official version.
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        $this->cupResult($category, $this->cupFixtures($category, 'final')[0], $admin);
        [$third] = $this->cupFixtures($category, 'third_place');
        app(MatchResultReportService::class)->submitReport($third, $this->sideUser($third, 'home'), 10, 4, confirmed: true);
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $before = $this->rows([...self::AGGREGATE, 'game_matches', 'match_result_reports', 'game_match_result_revisions']);
        $this->assertDispute($third, false)->assertConflict();
        $this->assertSame($before, $this->rows([...self::AGGREGATE, 'game_matches', 'match_result_reports', 'game_match_result_revisions']));
        $this->assertSame($result->source_digest, app(VerifyCupOfficialResult::class)->verify($result->id)['root']['source_digest']);

        // Reopening lifts the protection without losing the direct origin of the result.
        app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Revisar el tercer puesto');
        $this->assertDispute($third, true)->assertOk();
    }

    public function test_third_place_rescheduling_keeps_v1_history_and_is_rejected_under_current_v2(): void
    {
        // Copa v1: the official version leaves the third place editable, so the
        // agreed participant reschedule and the administrative calendar change proceed.
        $fixture = $this->createReadySinglesCup();
        $legacyCategory = $fixture['category'];
        $legacyAdmin = $this->createActiveAdmin();
        $legacy = app(OfficializeCupResultService::class)->officialize($legacyCategory, $legacyAdmin);
        [$legacyThird] = $this->cupFixtures($legacyCategory, 'third_place');
        $legacyThird = $this->cupResult($legacyCategory, $legacyThird, $legacyAdmin, 'scheduled');
        $legacyOfficial = $this->rows(self::AGGREGATE);
        $revisions = DB::table('game_match_result_revisions')->where('game_match_id', $legacyThird->id)->count();
        $venue = Venue::factory()->create();
        $target = CarbonImmutable::parse($legacyThird->getRawOriginal('scheduled_date'))->setTime(20, 0);
        $this->agreeReschedule($legacyThird, $venue, $target)->assertOk()
            ->assertJsonPath('message', 'Reprogramación confirmada correctamente.');
        $this->assertSame([$target->format('Y-m-d H:i:s'), $venue->id],
            [$legacyThird->fresh()->getRawOriginal('scheduled_date'), $legacyThird->fresh()->venue_id]);
        $this->assertSame(['validated', 'validated'], DB::table('match_reschedule_requests')
            ->where('game_match_id', $legacyThird->id)->orderBy('id')->pluck('status')->all());
        // A participant reschedule is a calendar change, never a result revision.
        $this->assertSame($revisions, DB::table('game_match_result_revisions')->where('game_match_id', $legacyThird->id)->count());
        $moved = $target->addDay();
        app(MatchResultService::class)->updateFromAdmin($legacyThird->fresh(), $legacyCategory->id, $moved, $venue->id, 'scheduled',
            null, null, $legacyAdmin, app(MatchWritePrecondition::class)->token($legacyThird->fresh(), false));
        $this->assertSame($moved->format('Y-m-d H:i:s'), $legacyThird->fresh()->getRawOriginal('scheduled_date'));
        $this->assertSame($legacyOfficial, $this->rows(self::AGGREGATE));
        $this->assertSame('official', $legacy->fresh()->status->value);

        // Copa v2: a request submitted before emission cannot be confirmed afterwards.
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $final, $admin);
        $requested = CarbonImmutable::parse($third->getRawOriginal('scheduled_date'))->setTime(20, 0);
        $this->actingAs(User::findOrFail($third->homeEntry->player->user_id))
            ->postJson("/api/v1/matches/{$third->id}/request-reschedule", $this->reschedulePayload($venue, $requested))
            ->assertOk()->assertJsonPath('data.status', 'submitted');
        $third = $this->cupResult($category, $third->fresh(), $admin);
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $verified = app(VerifyCupOfficialResult::class)->verify($result->id);
        $tables = ['game_matches', 'match_reschedule_requests', 'game_match_result_revisions', 'match_result_reports', ...self::AGGREGATE];
        $before = $this->rows($tables);

        $this->actingAs(User::findOrFail($third->awayEntry->player->user_id))
            ->postJson("/api/v1/matches/{$third->id}/confirm-reschedule")
            ->assertStatus(409)->assertJsonPath('data', null)
            ->assertJsonPath('message', (new OfficialResultMutationBlockedException)->getMessage());
        $this->actingAs(User::findOrFail($third->awayEntry->player->user_id))
            ->postJson("/api/v1/matches/{$third->id}/request-reschedule", $this->reschedulePayload($venue, $requested))
            ->assertStatus(422);
        $this->expectBlocked(fn () => app(MatchResultService::class)->updateFromAdmin($third->fresh(), $category->id,
            $requested->addDay(), $venue->id, 'validated', $third->home_score, $third->away_score, $admin,
            app(MatchWritePrecondition::class)->token($third->fresh(), false)));

        // Schedule, venue occupancy, requests, revisions and the official aggregate are byte-identical.
        $this->assertSame($before, $this->rows($tables));
        $this->assertSame($verified, app(VerifyCupOfficialResult::class)->verify($result->id));

        // Reopening the v2 version releases the confirmation through the same route.
        app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Liberar el calendario del tercer puesto', $result->id);
        $this->cupResult($category, $third->fresh(), $admin, 'scheduled');
        $this->actingAs(User::findOrFail($third->awayEntry->player->user_id))
            ->postJson("/api/v1/matches/{$third->id}/confirm-reschedule")->assertOk();
        $this->assertSame([$requested->format('Y-m-d H:i:s'), $venue->id],
            [$third->fresh()->getRawOriginal('scheduled_date'), $third->fresh()->venue_id]);
        $this->assertSame($verified['payload'], app(VerifyCupOfficialResult::class)->verify($result->id)['payload']);
    }

    public function test_readiness_distinguishes_blockers_and_the_writer_refuses_them_without_writing(): void
    {
        [$category, $admin] = $this->accreditedCup(draw: false);
        $evaluator = app(EvaluateCupOfficializationReadinessV2::class);
        $tables = [...self::AGGREGATE, ...self::LEAGUE];
        $before = $this->rows($tables);
        $this->assertSame('no_accredited_draw', $evaluator->evaluate($category->id)->status);
        $this->assertNotReady($category, $admin, ['no_accredited_draw']);

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        [$first, $second] = $this->cupFixtures($category, 'semifinal');
        $this->cupResult($category, $first, $admin, 'submitted');
        $readiness = $evaluator->evaluate($category->id);
        $this->assertSame('sporting_blocker', $readiness->status);
        $this->assertSame(['resolve_pending_report', 'required_match_pending', 'cup_classification_incomplete'], $readiness->reasonCodes());
        $this->assertNotReady($category, $admin, ['resolve_pending_report', 'required_match_pending', 'cup_classification_incomplete']);
        $this->cupResult($category, $first->fresh(), $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $final, $admin);
        $this->confirmCupWithdrawal($category, $admin, $third->home_entry_id);
        $ready = $evaluator->evaluate($category->id);
        $this->assertSame(['ready', 1, true], [$ready->status, $ready->nextVersion, $ready->isReady()]);
        // Double withdrawal in third place blocks the whole classification even with a champion.
        $this->confirmCupWithdrawal($category, $admin, $third->away_entry_id);
        $this->assertSame(['double_withdrawal', 'cup_classification_incomplete'], $evaluator->evaluate($category->id)->reasonCodes());
        $this->assertNotReady($category, $admin, ['double_withdrawal', 'cup_classification_incomplete']);
        $this->assertSame(array_intersect_key($before, array_flip(self::AGGREGATE)), array_intersect_key($this->rows($tables), array_flip(self::AGGREGATE)));

        // A genuine score altered outside the journal is a technical failure, never a sporting blocker.
        DB::table('game_matches')->where('id', $first->id)->update(['home_score' => 9]);
        $this->assertSame(['technical_failure', ['cup_source_integrity']],
            [$evaluator->evaluate($category->id)->status, $evaluator->evaluate($category->id)->reasonCodes()]);
        $this->assertInstanceOf(OfficialResultSourceIntegrityException::class,
            $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin)));

        $this->assertDatabaseCount('cup_official_sources', 0);
        $this->assertDatabaseCount('cup_official_participants', 0);
    }

    public function test_a_legacy_v1_bracket_lacks_provenance_and_keeps_its_v1_contract(): void
    {
        $fixture = $this->createReadySinglesCup();
        $category = $fixture['category'];
        $admin = $this->createActiveAdmin();
        $this->assertSame('missing_draw_provenance', app(EvaluateCupOfficializationReadinessV2::class)->evaluate($category->id)->status);
        $this->assertNotReady($category, $admin, ['missing_draw_provenance']);
        $legacy = app(OfficializeCupResultService::class)->officialize($category, $admin);
        $resolver = app(CupOfficialSchemaResolver::class);
        $this->assertSame(CupOfficialSchemaResolver::V1, $resolver->resolve($legacy->id));
        $this->assertNull(app(VerifyCupOfficialResult::class)->verifyStored($legacy->id));
        $this->assertInstanceOf(OfficialResultSourceIntegrityException::class,
            $this->failure(fn () => app(VerifyCupOfficialResult::class)->verify($legacy->id)));
        $this->assertSame(1, DB::table('category_official_cup_winners')->where('official_result_id', $legacy->id)->count());
        // Copa v1 historically leaves the third place editable.
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $third, $admin, 'scheduled');
        $this->assertInstanceOf(OfficialResultSourceIntegrityException::class,
            $this->failure(fn () => app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Recorrido v2 sobre v1')));
        app(ReopenCupResultService::class)->reopen($category, $admin, 'Reapertura v1', $legacy->id);
        $this->assertSame('reopened', $legacy->fresh()->status->value);
    }

    public function test_privileged_removal_of_v2_evidence_fails_closed_instead_of_reading_v1(): void
    {
        [$category, $admin, , , , $third] = $this->resolvedCup();
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $resolver = app(CupOfficialSchemaResolver::class);
        $this->withoutImmutability(function () use ($result, $resolver, $category, $admin, $third): void {
            DB::table('cup_official_sources')->where('official_result_id', $result->id)->delete();
            $this->assertIntegrity(fn () => $resolver->resolve($result->id), 'posiciones de Copa sin fuente v2');
            DB::table('cup_official_participants')->where('official_result_id', $result->id)->delete();
            $this->assertIntegrity(fn () => $resolver->resolve($result->id), 'cuadro acreditado vigente sin evidencia v2');
            $this->assertIntegrity(fn () => app(ReopenCupResultService::class)->reopen($category, $admin, 'Lectura v1 forzada'), 'cuadro acreditado');
            $this->assertIntegrity(fn () => app(ReopenCupOfficialResultV2::class)->reopen($category, $admin, 'Lectura v2'), 'cuadro acreditado');
            // The match guard dispatches by evidence and fails closed on the third place too.
            $this->assertIntegrity(fn () => $this->cupResult($category, $third->fresh(), $admin, 'scheduled'), 'cuadro acreditado');
        });
    }

    public static function tampering(): array
    {
        return [
            'snapshot score' => ['snapshot', 'snapshots de resultados genuinos'],
            'root ordinal' => ['version', 'raíz, ordinal y digest'],
            'root digest' => ['digest', 'raíz, ordinal y digest'],
            'issuance audit' => ['audit', 'auditoría de emisión'],
            'cup v1 projection' => ['winner', 'proyecciones ajenas'],
            'participant identity' => ['identity', 'posiciones e identidades'],
            'participant position' => ['position', 'posiciones e identidades'],
            'coordinates with recomputed digest' => ['coordinates', 'coordenadas de las rondas'],
            'coordinates of another root' => ['coordinates-root', 'coordenadas de la raíz'],
            'source trajectory with recomputed digests' => ['positions', 'trayectorias'],
            'revision prefix with recomputed digests' => ['revisions', 'Revisiones históricas'],
        ];
    }

    #[DataProvider('tampering')]
    public function test_the_historical_verifier_rejects_each_altered_component(string $case, string $field): void
    {
        [$category, $admin] = $this->resolvedCup();
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $id = $result->id;
        $this->withoutImmutability(function () use ($case, $id, $category): void {
            $source = (array) DB::table('cup_official_sources')->where('official_result_id', $id)->sole();
            $payload = json_decode($source['canonical_payload'], true);
            $coordinates = json_decode($source['coordinates_payload'], true);
            $rewrite = function (array $payload) use ($id): void {
                $bytes = Json::encode($payload);
                DB::table('cup_official_sources')->where('official_result_id', $id)
                    ->update(['canonical_payload' => $bytes, 'payload_digest' => hash('sha256', $bytes)]);
                DB::table('category_official_results')->where('id', $id)->update(['source_digest' => hash('sha256', $bytes)]);
            };
            match ($case) {
                'snapshot' => DB::table('category_official_result_match_snapshots')->where('official_result_id', $id)
                    ->orderBy('id')->limit(1)->update(['away_score' => 9]),
                'version' => DB::table('category_official_results')->where('id', $id)->update(['version' => 2]),
                'digest' => DB::table('category_official_results')->where('id', $id)->update(['source_digest' => str_repeat('a', 64)]),
                'audit' => DB::table('category_official_results')->where('id', $id)->update(['officialized_by_name_snapshot' => 'Otra persona']),
                'winner' => DB::table('category_official_cup_winners')->insert(['official_result_id' => $id, 'source_entry_id' => 1,
                    'source_player_id' => 1, 'entry_type' => 'player', 'source_final_match_id' => 1, 'display_name_snapshot' => 'X',
                    'created_at' => now(), 'updated_at' => now()]),
                'identity' => DB::table('cup_official_participants')->where('official_result_id', $id)->where('final_position', 1)
                    ->update(['public_display_name' => 'Nombre alterado']),
                'position' => DB::table('cup_official_participants')->where('official_result_id', $id)->where('final_position', 4)
                    ->update(['position_source' => 'walkover']),
                'coordinates', 'coordinates-root' => (function () use ($coordinates, $id, $case, $category): void {
                    if ($case === 'coordinates') {
                        $coordinates['rounds'][2]['stage'] = 'final';
                    } else {
                        $coordinates['official_result']['id'] = $id + 1;
                    }
                    $bytes = Json::encode($coordinates);
                    DB::table('cup_official_sources')->where('official_result_id', $id)
                        ->update(['coordinates_payload' => $bytes, 'coordinates_digest' => hash('sha256', $bytes)]);
                    $this->assertSame($category->id, $coordinates['category']['id']);
                })(),
                'positions' => $rewrite(array_replace_recursive($payload, ['positions' => [2 => ['entry_id' => $payload['positions'][3]['entry_id']]]])),
                'revisions' => $rewrite(array_replace_recursive($payload, ['fixtures' => [1 => ['revisions' => [0 => ['digest' => str_repeat('b', 64)]]]]])),
            };
        });
        $this->assertIntegrity(fn () => app(VerifyCupOfficialResult::class)->verify($id), $field);
    }

    public function test_a_deleted_issuer_keeps_the_immutable_audit_copy(): void
    {
        [$category, $admin] = $this->resolvedCup();
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        // The root's issuer key is SET NULL by the user FK; the source keeps the original issuer.
        DB::table('category_official_results')->where('id', $result->id)->update(['officialized_by_user_id' => null]);
        $verified = app(VerifyCupOfficialResult::class)->verify($result->id);
        $this->assertSame($admin->id, $verified['source']['actor_user_id']);
        DB::table('category_official_results')->where('id', $result->id)->update(['officialized_by_user_id' => $this->createActiveAdmin()->id]);
        $this->assertIntegrity(fn () => app(VerifyCupOfficialResult::class)->verify($result->id), 'auditoría de emisión');
    }

    public static function faults(): array
    {
        return [
            'root' => ['category_official_results'], 'source' => ['cup_official_sources'],
            'positions' => ['cup_official_participants'], 'snapshots' => ['category_official_result_match_snapshots'],
            'reverification' => ['verification'],
        ];
    }

    #[DataProvider('faults')]
    public function test_a_fault_at_each_persistence_point_restores_the_whole_state(string $point): void
    {
        [$category, $admin] = $this->resolvedCup();
        $tables = [...self::AGGREGATE, ...self::LEAGUE];
        $before = $this->rows($tables);
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterStatement = static function (string $sql) use ($point, $pdo): void {
            if ($point === 'verification' && str_starts_with($sql, 'insert into `cup_official_participants`')) {
                // Same physical transaction: an altered projection must be caught before COMMIT.
                $pdo->exec("UPDATE category_official_results SET officialized_by_name_snapshot = 'Alterado' WHERE competition_part = 'cup'");
            } elseif ($point !== 'verification' && str_starts_with($sql, 'insert into `'.$point.'`')) {
                throw new RuntimeException('Fallo controlado en '.$point);
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $failure = $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin));
        if ($point === 'verification') {
            $this->assertInstanceOf(OfficialResultSourceIntegrityException::class, $failure);
            $this->assertStringContainsString('auditoría de emisión', $failure->getMessage());
        } else {
            $this->assertInstanceOf(CompetitionTransactionFailureException::class, $failure);
            $this->assertSame('rolled_back', $failure->outcome);
        }
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame($before, $this->rows($tables));

        $pdo->afterStatement = null;
        $result = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $this->assertSame(1, $result->version);
        app(VerifyCupOfficialResult::class)->verify($result->id);
    }

    public function test_an_uncertain_commit_is_propagated_and_never_replayed_into_a_second_version(): void
    {
        [$category, $admin] = $this->resolvedCup();
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterCommit = static fn () => throw new RuntimeException('Acuse COMMIT perdido de forma controlada');
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $failure = $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin));
        $this->assertInstanceOf(CompetitionTransactionFailureException::class, $failure);
        $this->assertSame('commit_uncertain', $failure->outcome);
        $pdo->afterCommit = null;
        $root = DB::table('category_official_results')->where('competition_part', 'cup')->sole();
        app(VerifyCupOfficialResult::class)->verify($root->id);
        $this->assertInstanceOf(CupAlreadyOfficialException::class,
            $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin)));
        $this->assertSame(1, DB::table('cup_official_sources')->count());
    }

    public function test_emission_rejects_an_ambient_transaction_before_touching_the_callers_work(): void
    {
        [$category, $admin] = $this->resolvedCup();
        $failure = $this->failure(fn () => DB::transaction(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin)));
        $this->assertInstanceOf(CompetitionTransactionFailureException::class, $failure);
        $this->assertSame('not_started', $failure->outcome);
        $this->assertDatabaseCount('cup_official_sources', 0);
    }

    private function sideUser(GameMatch $match, string $side): User
    {
        return User::findOrFail($match->{$side.'Entry'}->player->user_id);
    }

    /**
     * @param  array{int, int}  $direct
     * @param  array{int, int}  $dispute
     * @param  array{int, int}  $resolution
     */
    private function disputeAndResolve(GameMatch $match, User $admin, array $direct, array $dispute, array $resolution, ?Closure $whileOpen = null): void
    {
        $reports = app(MatchResultReportService::class);
        $reports->submitReport($match, $this->sideUser($match, 'home'), ...[...$direct, null, false, true]);
        $reports->disputeResult($match, $this->sideUser($match, 'away'), ...$dispute);
        $this->assertSame('under_review', $match->fresh()->status->value);
        if ($whileOpen !== null) {
            $whileOpen();
        }
        app(MatchResultService::class)->resolveConflict($match->fresh(), $resolution[0], $resolution[1], $admin,
            writePrecondition: app(MatchWritePrecondition::class)->token($match->fresh(), false));
    }

    /** The offered option and the real write must agree. */
    private function assertDispute(GameMatch $match, bool $offered): TestResponse
    {
        $this->actingAs($this->sideUser($match, 'away'));
        $this->getJson("/api/v1/matches/{$match->id}/workflow")->assertOk()->assertJsonPath('data.workflow.can_dispute', $offered);

        return $this->postJson("/api/v1/matches/{$match->id}/dispute-result", ['home_score' => 4, 'away_score' => 10]);
    }

    private function agreeReschedule(GameMatch $match, Venue $venue, CarbonImmutable $at): TestResponse
    {
        $this->actingAs(User::findOrFail($match->homeEntry->player->user_id))
            ->postJson("/api/v1/matches/{$match->id}/request-reschedule", $this->reschedulePayload($venue, $at))
            ->assertOk()->assertJsonPath('data.status', 'submitted');

        return $this->actingAs(User::findOrFail($match->awayEntry->player->user_id))
            ->postJson("/api/v1/matches/{$match->id}/confirm-reschedule");
    }

    private function reschedulePayload(Venue $venue, CarbonImmutable $at): array
    {
        return ['scheduled_date' => $at->format('Y-m-d'), 'scheduled_time' => $at->format('H:i'), 'venue_id' => $venue->id, 'comment' => null];
    }

    private function assertNotReady(Category $category, User $admin, array $codes): void
    {
        $failure = $this->failure(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin));
        $this->assertInstanceOf(CupOfficializationNotReadyException::class, $failure);
        $this->assertSame($codes, $failure->reasonCodes());
    }

    private function expectBlocked(Closure $action): void
    {
        $this->assertInstanceOf(OfficialResultMutationBlockedException::class, $this->failure($action));
    }

    private function assertIntegrity(Closure $action, string $field): void
    {
        $failure = $this->failure($action);
        $this->assertInstanceOf(OfficialResultSourceIntegrityException::class, $failure, $failure::class.': '.$failure->getMessage());
        $this->assertStringContainsString($field, $failure->getMessage());
    }

    private function withoutImmutability(Closure $action): void
    {
        $triggers = ['cup_official_sources_no_update', 'cup_official_sources_no_delete',
            'cup_official_participants_no_update', 'cup_official_participants_no_delete'];
        foreach ($triggers as $trigger) {
            DB::unprepared("DROP TRIGGER {$trigger}");
        }
        try {
            $action();
        } finally {
            // Isolated fixture recovery of the literal B4.3b triggers.
            foreach (explode("\n", trim(file_get_contents(database_path('schema/cup-official-v2/immutability.sql')))) as $line) {
                DB::unprepared(rtrim($line, ';'));
            }
        }
    }

    private function versionRows(int $id): array
    {
        return [
            'root' => (array) DB::table('category_official_results')->where('id', $id)->sole(),
            'source' => (array) DB::table('cup_official_sources')->where('official_result_id', $id)->sole(),
            'participants' => DB::table('cup_official_participants')->where('official_result_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'snapshots' => DB::table('category_official_result_match_snapshots')->where('official_result_id', $id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }

    private function withoutLifecycle(array $rows): array
    {
        $rows['root'] = array_diff_key($rows['root'], array_flip(['status', 'current_slot', 'reopened_at', 'reopened_by_user_id',
            'reopened_by_name_snapshot', 'reopen_reason']));

        return $rows;
    }

    private function rows(array $tables): array
    {
        return array_combine($tables, array_map($this->cupDatabaseRows(...), $tables));
    }

    private function failure(Closure $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $failure) {
            return $failure;
        }

        $this->fail('Se esperaba un rechazo.');
    }
}
