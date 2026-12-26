<?php

namespace Tests\Feature;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\LeagueAlreadyOfficialException;
use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\PublicIdentityAuthorization;
use App\Services\CategoryArchiveService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\OfficializeLeagueResultService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;
use Tests\Support\LegacyResultFlow;

class LeagueOfficializationOperationalConcurrencyTest extends AncestorRaceTestCase
{
    #[DataProvider('orders')]
    public function test_emission_and_reopening_serialize_against_the_expected_version(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $category = $fixture['category'];
        $admin = $this->createActiveAdmin();
        $original = app(OfficializeLeagueResultService::class)->officialize($category, $admin);
        $emit = ['operation' => 'officialize', 'category' => $category->id, 'user' => $admin->id];
        $reopen = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $original->id];

        [$emission, $reopening, $before, $after] = $this->compete($emitFirst, $emit, $reopen);
        $this->assertResolution($reopening, null);
        $this->assertResolution($emission, $emitFirst ? LeagueAlreadyOfficialException::class : null);
        $this->assertSame($emitFirst ? ['reopened'] : ['reopened', 'official'], array_column($after['category_official_results'], 'status'));
        foreach (['category_official_result_sources', 'category_official_result_participants', 'category_official_league_rows',
            'category_official_result_match_snapshots'] as $table) {
            $this->assertSame($before[$table], array_values(array_filter($after[$table], fn ($row) => $row['official_result_id'] === $original->id)));
        }
        foreach ($after['category_official_results'] as $result) {
            $this->assertSame($original->source_digest, $result['source_digest']);
            app(VerifyLeagueOfficialResult::class)->verify($result['id'], LeagueOfficialSourceV2::SCHEMA);
        }
    }

    #[DataProvider('orders')]
    public function test_emission_and_a_finalizing_report_use_one_committed_result(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true, completed: false);
        $match = $fixture['matches']->sole();
        $admin = $this->createActiveAdmin();
        LegacyResultFlow::report($match, $match->awayEntry->player->user, 10, 0);
        $emit = ['operation' => 'officialize', 'category' => $fixture['category']->id, 'user' => $admin->id];
        $report = ['operation' => 'league-report-confirm', 'match' => $match->id, 'user' => $match->homeEntry->player->user_id];

        [$emission, $reported, , $after] = $this->compete($emitFirst, $emit, $report);
        $this->assertResolution($reported, null);
        $this->assertResolution($emission, $emitFirst ? LeagueOfficializationNotReadyException::class : null);
        $this->assertCount(2, $after['match_result_reports']);
        $this->assertSame('validated', $after['game_matches'][0]['status']);
        $this->assertCount($emitFirst ? 0 : 1, $after['category_official_result_sources']);
        if (! $emitFirst) {
            $this->assertSame(10, $after['category_official_result_match_snapshots'][0]['home_score']);
            $this->assertSame(0, $after['category_official_result_match_snapshots'][0]['away_score']);
        }
    }

    #[DataProvider('orders')]
    public function test_emission_and_a_direct_result_use_one_committed_result(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true, completed: false);
        $match = $fixture['matches']->sole();
        $emit = ['operation' => 'officialize', 'category' => $fixture['category']->id, 'user' => $this->createActiveAdmin()->id];
        $report = ['operation' => 'report', 'match' => $match->id, 'user' => $match->homeEntry->player->user_id];

        [$emission, $reported, , $after] = $this->compete($emitFirst, $emit, $report);
        $this->assertResolution($reported, null);
        $this->assertResolution($emission, $emitFirst ? LeagueOfficializationNotReadyException::class : null);
        $this->assertCount(1, $after['match_result_reports']);
        $this->assertSame('validated', $after['game_matches'][0]['status']);
        $this->assertCount($emitFirst ? 0 : 1, $after['category_official_result_sources']);
    }

    #[DataProvider('orders')]
    public function test_emission_serializes_with_correction_and_preserves_its_committed_score(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true);
        $category = $fixture['category'];
        $match = $fixture['matches']->sole();
        $admin = $this->createActiveAdmin();
        $emit = ['operation' => 'officialize', 'category' => $category->id, 'user' => $admin->id];
        $correct = ['operation' => 'correct-league-result', 'category' => $category->id, 'match' => $match->id, 'user' => $admin->id,
            'write_precondition' => AdministrativeMatchPrecondition::for($match)];

        [$emission, $corrected, $before, $after] = $this->compete($emitFirst, $emit, $correct);
        $this->assertResolution($emission, null);
        $this->assertResolution($corrected, $emitFirst ? OfficialResultMutationBlockedException::class : null);
        $this->assertCount(count($before['game_match_result_revisions']) + (int) ! $emitFirst, $after['game_match_result_revisions']);
        $snapshot = $after['category_official_result_match_snapshots'][0];
        $this->assertSame($emitFirst ? 2 : 9, min($snapshot['home_score'], $snapshot['away_score']));
    }

    #[DataProvider('orders')]
    public function test_emission_respects_archive_and_archive_revalidates_its_preview(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true);
        $category = $fixture['category'];
        $admin = $this->createActiveAdmin();
        $emit = ['operation' => 'officialize', 'category' => $category->id, 'user' => $admin->id];
        $archive = ['operation' => 'archive', 'category' => $category->id, 'user' => $admin->id,
            'digest' => app(CategoryArchiveService::class)->preview($category, 'archived', $admin)['digest']];

        [$emission, $archived, , $after] = $this->compete($emitFirst, $emit, $archive);
        $this->assertResolution($emission, $emitFirst ? null : CategoryArchivedException::class);
        $this->assertResolution($archived, $emitFirst ? InvalidArgumentException::class : null);
        $this->assertCount($emitFirst ? 0 : 1, $after['category_archive_events']);
        $this->assertCount($emitFirst ? 1 : 0, $after['category_official_result_sources']);
        if ($emitFirst) {
            $archiveService = app(CategoryArchiveService::class);
            foreach (['archived', 'reactivated'] as $action) {
                $preview = $archiveService->preview($category->fresh(), $action, $admin);
                $archiveService->confirm($category->fresh(), $action, $admin, 'Archivo con la versión vigente', $preview['digest']);
            }
            $reactivated = $this->snapshot($this->observer());
            foreach (['category_official_results', 'category_official_result_sources', 'category_official_result_participants',
                'category_official_league_rows', 'category_official_result_match_snapshots'] as $table) {
                $this->assertSame($after[$table], $reactivated[$table]);
            }
        }
    }

    #[DataProvider('orders')]
    public function test_unsupported_emission_and_real_direct_deletion_preserve_typed_absence(bool $emitFirst): void
    {
        $category = Category::factory()->create();
        $admin = $this->createActiveAdmin();
        $emit = ['operation' => 'officialize', 'category' => $category->id, 'user' => $admin->id];
        $delete = ['operation' => 'delete', 'kind' => 'category', 'root' => $category->id, 'http' => 'service'];

        [$emission, $deleted, , $after] = $this->compete($emitFirst, $emit, $delete);
        $this->assertResolution($emission, $emitFirst ? LeagueOfficializationNotReadyException::class : ModelNotFoundException::class);
        if (! $emitFirst) {
            $this->assertSame(Category::class, $emission['missing_model']);
            $this->assertSame([$category->id], $emission['missing_ids']);
        }
        $this->assertResolution($deleted, null);
        $this->assertSame([], $after['categories']);
        $this->assertSame([], $after['category_official_results']);
    }

    #[DataProvider('orders')]
    public function test_locked_actor_deactivation_is_seen_by_emission(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true);
        $admin = $this->createActiveAdmin();
        $emit = ['operation' => 'officialize', 'category' => $fixture['category']->id, 'user' => $admin->id];
        $deactivate = ['operation' => 'deactivate-actor', 'user' => $admin->id];
        [$emission, $deactivated, , $after] = $this->compete($emitFirst, $emit, $deactivate, 'users', $admin->id);
        $this->assertResolution($deactivated, null);
        $this->assertResolution($emission, $emitFirst ? null : InvalidOfficialResultActorException::class);
        $this->assertFalse($admin->fresh()->active);
        $this->assertCount($emitFirst ? 1 : 0, $after['category_official_result_sources']);
    }

    #[DataProvider('orders')]
    public function test_locked_authorization_revocation_is_reflected_only_if_committed_before_emission(bool $emitFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true);
        $admin = $this->createActiveAdmin();
        $player = $fixture['players']->first();
        $player->update(['birth_date' => now()->subYears(13)->format('Y-m-d'), 'nickname' => 'Alias autorizado']);
        $authorization = PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $player->id, 'mode' => 'alias']);
        // The authorization worker uses the same service as the administrative route.
        $emit = ['operation' => 'officialize', 'category' => $fixture['category']->id, 'user' => $admin->id, 'identity_enabled' => true];
        $revoke = ['operation' => 'revoke-public-identity', 'authorization' => $authorization->id, 'user' => $admin->id];
        [$emission, $revoked, , $after] = $this->compete($emitFirst, $emit, $revoke, 'public_identity_authorizations', $authorization->id);

        $this->assertResolution($revoked, null);
        $this->assertResolution($emission, null);
        $row = collect($after['category_official_result_participants'])->firstWhere('source_player_id', $player->id);
        $this->assertSame($emitFirst ? 'Alias autorizado' : 'Participante', $row['public_display_name']);
        $this->assertSame('revoked', $authorization->fresh()->state->value);
    }

    #[DataProvider('orders')]
    public function test_public_reader_observes_one_version_across_reopening(bool $readerFirst): void
    {
        $fixture = $this->createReadySinglesLeague(2, instrumented: true);
        $category = $fixture['category'];
        $category->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->championship->season->forceFill(['is_public' => true])->save();
        $admin = $this->createActiveAdmin();
        $original = app(OfficializeLeagueResultService::class)->officialize($category, $admin);
        $read = ['operation' => 'writer-http', 'route' => '/api/v1/categories/'.$category->id.'/official-results',
            'method' => 'GET', 'accept' => 'application/json'];
        if ($readerFirst) {
            $read['barriers'] = [['contains' => 'lock in share mode', 'for_update' => false]];
        }
        $reopen = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id,
            'expected_result' => $original->id];

        [$first, $second, $before, $after, $waits] = $this->race(
            $readerFirst ? $read : $reopen, $readerFirst ? $reopen : $read, 'categories', 'categories',
        );
        [$readResult, $reopened] = $readerFirst ? [$first, $second] : [$second, $first];
        $this->assertResolution($reopened, null);
        $this->assertSame('http', $readResult['status']);
        $this->assertSame(200, $readResult['http']);
        $this->assertSame([1, 1, 0], [$readResult['begins'], $readResult['commits'], $readResult['rollbacks']]);
        $this->assertSame('PRIMARY', $waits[0]['lock_index']);
        $this->assertSame('PRIMARY', $waits[0]['blocking_index']);
        $this->assertSame((string) $category->id, $waits[0]['lock_data']);
        $this->assertSame($waits[0]['lock_data'], $waits[0]['blocking_data']);
        $this->assertSame($readerFirst ? 'READ COMMITTED' : 'REPEATABLE READ', $waits[0]['requester_isolation']);
        $this->assertSame($readerFirst ? 'REPEATABLE READ' : 'READ COMMITTED', $waits[0]['blocker_isolation']);
        $this->assertStringStartsWith($readerFirst ? 'X' : 'S', $waits[0]['lock_mode']);
        $this->assertStringStartsWith($readerFirst ? 'S' : 'X', $waits[0]['blocking_mode']);
        $observed = $this->evidence['wait_observed_ns'];
        $commit = collect($first['events'])->sole('event', 'commit_ack');
        $this->assertGreaterThan($observed, $commit['sent_ns']);
        $this->assertFalse($commit['physical']);
        $request = collect($second['sql'])->sole(fn ($statement) => isset($statement['sent_ns'], $statement['ack_ns'])
            && $statement['sent_ns'] <= $observed && $statement['ack_ns'] >= $commit['sent_ns']);
        $this->assertStringContainsString('from `categories`', $request['sql']);
        $this->assertStringContainsString($readerFirst ? 'for update' : 'lock in share mode', $request['sql']);
        $this->assertSame('reopened', $after['category_official_results'][0]['status']);
        $this->assertSame($before['category_official_league_rows'], $after['category_official_league_rows']);
        $public = $readResult['json']['data']['league'];
        if ($readerFirst) {
            $this->assertSame(1, $public['version']);
            $this->assertCount(2, $public['ranking']);
        } else {
            $this->assertNull($public);
        }
    }

    public static function orders(): array
    {
        return ['emit-first' => [true], 'mutation-first' => [false]];
    }

    private function compete(bool $emitFirst, array $emit, array $other, string $table = 'categories', ?int $id = null): array
    {
        [$first, $second, $before, $after] = $this->race($emitFirst ? $emit : $other,
            $emitFirst ? $other : $emit, $table, $table, $id ?? $emit['category']);

        return [$emitFirst ? $first : $second, $emitFirst ? $second : $first, $before, $after];
    }

    private function assertResolution(array $result, ?string $exception): void
    {
        $this->assertSame($exception === null ? 'ok' : 'exception', $result['status'], json_encode($result['chain'] ?? []));
        $this->assertSame($exception, $result['class'] ?? null);
        $this->assertSame($exception === null ? [1, 1, 0] : [1, 0, 1], [$result['begins'], $result['commits'], $result['rollbacks']]);
    }
}
