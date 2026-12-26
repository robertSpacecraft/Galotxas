<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Models\Category;
use App\Models\Player;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultService;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Storage;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\AncestorRaceState;
use Tests\Support\MonotonicDeadline;
use Tests\TestCase;

class CategoryDestructiveWriterConcurrencyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialCupFixture;
    use CreatesOfficialLeagueFixture;
    use CreatesResultRevisionFixtures;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private array $workers = [];

    private array $directories = [];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/e6-destructive-matrix-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        config(['media.disk' => 'e6_race', 'filesystems.disks.e6_race' => ['driver' => 'local', 'root' => $this->directory.'/media', 'throw' => true]]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->directories as $directory) {
                file_put_contents($directory.'/release', '1');
                file_put_contents($directory.'/start', '1');
            }
            foreach ($this->workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            app('files')->deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    public static function writers(): array
    {
        $cases = [];
        foreach (['report', 'admin', 'reset', 'withdraw', 'request', 'confirm', 'officialize', 'officialize-cup', 'league', 'league-regenerate', 'cup', 'cup-regenerate', 'cup-finals', 'cup-preparatory', 'cup-regenerate-preparatory', 'cup-delete', 'ensure', 'register', 'team'] as $operation) {
            foreach ([true, false] as $writerFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[$operation.'-'.($writerFirst ? 'writer' : 'delete').'-'.$http] = [$operation, $writerFirst, $http];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('writers')]
    public function test_real_writer_and_http_deletion_serialize_without_losing_history(string $operation, bool $writerFirst, string $http): void
    {
        $leagueOfficialization = $operation === 'officialize';
        $f = $this->writerFixture($operation === 'team' ? 'doubles' : 'singles',
            withMatch: ! in_array($operation, ['ensure', 'register', 'team'], true));
        $payload = $this->writerPayload($f, $operation);
        $payload += ['category' => $f['category']->id];
        if ($operation === 'reset') {
            app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id, CarbonImmutable::parse('2027-07-02 17:00:00'),
                $f['venue']->id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
        } elseif ($operation === 'confirm') {
            app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id);
        } elseif ($operation === 'withdraw') {
            $payload['withdrawal'] = $this->withdrawalPayload($f);
        } elseif ($leagueOfficialization || in_array($operation, ['officialize-cup', 'cup', 'cup-regenerate', 'cup-finals'], true)) {
            // These fixtures intentionally carry league history. Separate
            // preparatory Cup cases exercise the supported all-zero ranking.
            $ready = $operation === 'officialize-cup'
                ? $this->createReadySinglesCup(4)
                : $this->createReadySinglesLeague(4, instrumented: $leagueOfficialization);
            $f['category'] = $ready['category'];
            $payload['category'] = $ready['category']->id;
            if (! $leagueOfficialization) {
                $ready['category']->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
                $ready['category']->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
            }
            if (str_starts_with($operation, 'cup-')) {
                app(GenerateCupService::class)->generateSemifinals($ready['category']);
                if ($operation === 'cup-finals') {
                    foreach ($ready['category']->rounds()->where('type', 'cup')->firstOrFail()->matches as $semi) {
                        app(MatchResultService::class)->updateFromAdmin($semi, $ready['category']->id,
                            CarbonImmutable::parse($semi->scheduled_date), $semi->venue_id, 'validated', 10, 0,
                            $f['admin'], AdministrativeMatchPrecondition::for($semi));
                    }
                }
            }
        } elseif ($operation === 'ensure') {
            $payload['player'] = $this->registeredPlayer($f['category'])->id;
        } elseif ($operation === 'register') {
            $player = Player::factory()->create();
            $this->withApprovedChampionshipRequest($f['category'], $player);
            $payload['player'] = $player->id;
        } elseif ($operation === 'team') {
            $payload['player'] = $this->registeredPlayer($f['category'])->id;
            $payload['partner'] = $this->registeredPlayer($f['category'])->id;
        }
        if ($operation === 'league-regenerate') {
            app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        }
        if (in_array($operation, ['cup-regenerate-preparatory', 'cup-delete'], true)) {
            app(GenerateCupService::class)->generateSemifinals($f['category']);
        }
        $category = $f['category'];
        $key = app(MediaObjectKeyGenerator::class)->generate(MediaPurpose::Banner, 'png');
        $category->update(['image_path' => $key]);
        Storage::disk('e6_race')->put($key, 'owned cover');
        if ($operation === 'withdraw') {
            // The digest covers the complete category row, including its cover.
            $payload['withdrawal'] = $this->withdrawalPayload($f);
        }
        if (in_array($operation, ['admin', 'reset'], true)) {
            // A real administrative request supplies the token obtained BEFORE
            // the mutation, rather than opening a form transaction in the worker.
            $payload['write_precondition'] = AdministrativeMatchPrecondition::for($f['match']);
        }
        $monitor = $this->monitor();
        $snapshot = $leagueOfficialization ? AncestorRaceState::snapshot(...) : $this->snapshot(...);
        $before = $snapshot($monitor);
        fwrite(STDERR, "\nC1.1-C initial ".json_encode(['operation' => $operation, 'writer_first' => $writerFirst,
            'http' => $http, 'category' => $category->id, 'rows' => $before], JSON_THROW_ON_ERROR)."\n");
        $deletion = ['operation' => 'delete', 'category' => $category->id, 'admin' => $f['admin']->id, 'http' => $http];
        $firstPayload = $writerFirst ? $payload : $deletion;
        $secondPayload = $writerFirst ? $deletion : $payload;
        [$first, $firstDir, $blocker] = $this->start([...$firstPayload, 'hold' => true]);
        $this->release($firstDir, 'start');
        $this->until(fn () => is_file($firstDir.'/holding'), 'first category mutex', $firstDir);
        [$second, $secondDir, $requester] = $this->start($secondPayload);
        $this->release($secondDir, 'start');
        $lock = $this->waiting($monitor, $requester, $blocker, $secondDir, $category->id);
        if ($leagueOfficialization) {
            $this->assertSame('RECORD', $lock['lock_type']);
            $this->assertSame('X', $lock['lock_mode']);
            $this->assertSame('X', $lock['blocking_mode']);
            $this->assertSame('READ COMMITTED', $lock['requester_isolation']);
            $this->assertSame('READ COMMITTED', $lock['blocker_isolation']);
        }
        $this->assertSame($before, $snapshot($monitor), 'Neither transaction may publish before release');
        $this->release($firstDir, 'release');
        $firstResult = $this->outcome($first, $firstDir);
        $secondResult = $this->outcome($second, $secondDir);
        [$writer, $delete] = $writerFirst ? [$firstResult, $secondResult] : [$secondResult, $firstResult];
        $cupHistory = in_array($operation, ['cup', 'cup-regenerate', 'cup-finals'], true);
        $protectedInitially = in_array($operation, ['reset', 'confirm', 'league-regenerate'], true) || str_starts_with($operation, 'officialize') || $cupHistory;
        $protectedAfterWriter = in_array($operation, ['report', 'admin', 'reset', 'withdraw', 'confirm', 'league', 'league-regenerate'], true) || str_starts_with($operation, 'officialize') || $cupHistory;
        $deferred = $operation === 'request' && $writerFirst || $operation === 'confirm' && ! $writerFirst;
        $deleted = ! $protectedInitially && (! $writerFirst || ! $protectedAfterWriter && ! $deferred);
        $this->assertSame($deleted ? 0 : 1, (int) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn(), json_encode(['writer' => $writer, 'delete' => $delete], JSON_THROW_ON_ERROR));
        if ($http === 'api') {
            $this->assertSame($deleted ? 204 : 409, $delete['http'], json_encode($delete));
            if (! $deleted) {
                $this->assertNull($delete['json']['data']);
                $this->assertArrayNotHasKey('error', $delete['json']);
            }
        } else {
            $this->assertSame(302, $delete['http']);
            $this->assertArrayHasKey($deleted ? 'success' : 'error', $delete['flash']);
            $this->assertArrayNotHasKey($deleted ? 'error' : 'success', $delete['flash']);
        }
        if ($writerFirst || ! $deleted) {
            $this->assertSame('ok', $writer['status'], json_encode($writer));
            $this->assertGreaterThanOrEqual(1, $writer['commits']);
            if (! $deleted) {
                $this->assertCommittedRowsSurvive($writer['committed_snapshots'], $monitor);
                $this->assertEvidence($operation, $category->id, $monitor);
            } elseif ($operation === 'cup-delete') {
                $this->assertSame(['league'], array_column(end($writer['committed_snapshots'])['rounds'], 'type'));
            }
        } else {
            $this->assertSame('exception', $writer['status'], json_encode($writer));
            if (in_array($operation, ['league', 'league-regenerate'], true)) {
                $this->assertSame(ScheduleGenerationException::class, $writer['class']);
                $this->assertNull($writer['missing_model']);
                $this->assertSame([], $writer['missing_ids']);
            } else {
                $this->assertSame(ModelNotFoundException::class, $writer['class']);
                $this->assertSame(Category::class, $writer['missing_model']);
                $this->assertSame([$category->id], $writer['missing_ids']);
            }
            $this->assertNull($writer['errno']);
            $this->assertSame(0, $writer['commits']);
            $this->assertSame(1, $writer['rollbacks']);
        }
        if ($deleted) {
            $this->assertNoPartialCascade($category->id, $before, $writer['committed_snapshots'], $monitor);
        }
        $this->assertSame(! $deleted, Storage::disk('e6_race')->exists($key));
        $this->assertSame($deleted ? 1 : 0, count(array_filter($delete['media_deletes'], fn ($object) => $object === $key)));
        $this->assertSame($deleted ? 1 : 0, count(array_filter($delete['sql'], fn ($sql) => str_starts_with($sql, 'delete from `categories`'))));
        $this->assertSame(1, $delete['begins'], 'Never replay a destructive root');
        $this->assertSame($deleted ? 1 : 0, $delete['commits']);
        $this->assertSame($deleted ? 0 : 1, $delete['rollbacks']);
        foreach ([$writer, $delete] as $result) {
            $this->assertFalse($result['physical_active_on_exit']);
            $this->assertSame(0, $result['level_on_exit']);
            $this->assertSame(0, $result['pending_records']);
            $this->assertSame(0, $result['committed_records']);
        }
        // For actual result writers the category lock precedes every match X:
        // a waiting writer cannot hold the match and invert E6's lock order.
        if (in_array($operation, ['report', 'admin', 'reset', 'request', 'confirm'], true)) {
            $locks = array_values(array_filter($writer['sql'], fn ($sql) => str_contains($sql, 'for update')));
            $this->assertStringContainsString('from `categories`', $locks[0]);
        }
        $after = $snapshot($monitor);
        if ($leagueOfficialization) {
            $this->assertSame(1, $writer['begins']);
            $this->assertSame(1, $writer['commits']);
            $this->assertSame(0, $writer['rollbacks']);
            $message = $writerFirst ? OfficialResultMutationBlockedException::MESSAGE : CategoryDeletionConflictException::PROTECTED_MESSAGE;
            $this->assertSame($message, $http === 'api' ? $delete['json']['message'] : $delete['flash']['error']);
            $this->assertLeagueOfficializationState($category->id, $before, $after);
        }
        fwrite(STDERR, "\nC1.1-C {$operation}/{$http}/".($writerFirst ? 'writer-first' : 'delete-first')." connections={$writer['connection']},{$delete['connection']} deleted=".(int) $deleted."\n");
        fwrite(STDERR, "\nC1.1-C final ".json_encode($after, JSON_THROW_ON_ERROR)."\n");
    }

    public static function foreignEdges(): array
    {
        $cases = [];
        foreach (['home_entry_id', 'away_entry_id', 'winner_entry_id'] as $column) {
            foreach ([true, false] as $writerFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[] = [$column, $writerFirst, $http];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('foreignEdges')]
    public function test_physical_cross_category_fk_updates_remain_atomic_and_technical(string $column, bool $writerFirst, string $http): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        $category = $own->round->category;
        $actor = $this->createActiveAdmin();
        $key = app(MediaObjectKeyGenerator::class)->generate(MediaPurpose::Banner, 'png');
        $category->update(['image_path' => $key]);
        Storage::disk('e6_race')->put($key, 'owned cover');
        $writerPayload = ['operation' => 'foreign-fk', 'foreign_match' => $foreign->id, 'column' => $column, 'entry' => $own->home_entry_id];
        fwrite(STDERR, "\nC1.1-C FK initial ".json_encode(['column' => $column, 'writer_first' => $writerFirst,
            'http' => $http, 'category' => $category->id, 'rows' => $this->snapshot($this->monitor())], JSON_THROW_ON_ERROR)."\n");
        $deletion = ['operation' => 'delete', 'category' => $category->id, 'admin' => $actor->id, 'http' => $http,
            'barrier_table' => 'category_entries'];
        [$first, $firstDir, $blocker] = $this->start([...($writerFirst ? $writerPayload : $deletion), 'hold' => true]);
        $this->release($firstDir, 'start');
        $this->until(fn () => is_file($firstDir.'/holding'), 'first FK lock', $firstDir);
        [$second, $secondDir, $requester] = $this->start($writerFirst ? $deletion : $writerPayload);
        $this->release($secondDir, 'start');
        $monitor = $this->monitor();
        $this->waiting($monitor, $requester, $blocker, $secondDir);
        $this->release($firstDir, 'release');
        $a = $this->outcome($first, $firstDir);
        $b = $this->outcome($second, $secondDir);
        [$writer, $delete] = $writerFirst ? [$a, $b] : [$b, $a];
        $exists = (bool) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn();
        if ($writerFirst) {
            $this->assertSame('ok', $writer['status']);
            $this->assertTrue($exists);
            $this->assertCommittedRowsSurvive($writer['committed_snapshots'], $monitor);
            $this->assertSame($http === 'api' ? 500 : 302, $delete['http']);
            $this->assertSame('rolled_back', $http === 'api' ? $delete['json']['error']['outcome'] : $delete['flash']['category_deletion_diagnostic']['outcome']);
            $this->assertNull($delete['operational_diagnostics'][0]['databaseError']);
            $this->assertNull($delete['operational_diagnostics'][0]['databaseErrorSource']);
        } elseif ($exists) {
            // If InnoDB chooses E6 as a victim, the root rollback must be
            // confirmed and the surviving FK writer must persist atomically.
            $this->assertSame('ok', $writer['status']);
            $this->assertSame('rolled_back', $http === 'api' ? $delete['json']['error']['outcome'] : $delete['flash']['category_deletion_diagnostic']['outcome']);
            $this->assertCommittedRowsSurvive($writer['committed_snapshots'], $monitor);
            $this->assertSame(0, $delete['commits']);
            $this->assertSame(1213, $delete['operational_diagnostics'][0]['databaseError']);
            $this->assertSame('e6_connection', $delete['operational_diagnostics'][0]['databaseErrorSource']);
        } else {
            $this->assertSame('exception', $writer['status']);
            $this->assertSame(QueryException::class, $writer['class']);
            $this->assertContains($writer['errno'], [1452, 1213]);
            $this->assertSame(0, $writer['commits']);
            $this->assertSame($http === 'api' ? 204 : 302, $delete['http']);
            $this->assertSame($foreign->{$column}, $monitor->query('SELECT `'.$column.'` FROM game_matches WHERE id='.(int) $foreign->id)->fetchColumn());
        }
        $this->assertSame(1, (int) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $foreign->round->category_id)->fetchColumn());
        $this->assertSame($exists, Storage::disk('e6_race')->exists($key));
        $this->assertSame($exists ? 0 : 1, count(array_filter($delete['media_deletes'], fn ($item) => $item === $key)));
        $client = json_encode($http === 'api' ? $delete['json'] : $delete['flash']);
        $this->assertStringNotContainsString('SQLSTATE', $client);
        $this->assertStringNotContainsString('DENY_PROTECTED', $client);
        foreach ([$writer, $delete] as $result) {
            $this->assertFalse($result['physical_active_on_exit']);
            $this->assertSame(0, $result['level_on_exit']);
        }
        fwrite(STDERR, "\nC1.1-C FK final ".json_encode($this->snapshot($monitor), JSON_THROW_ON_ERROR)."\n");
    }

    public function test_report_http_after_committed_category_delete_is_typed_404_without_partial_work(): void
    {
        $f = $this->writerFixture();
        [$deletion, $deleteDir, $blocker] = $this->start(['operation' => 'delete', 'http' => 'api',
            'category' => $f['category']->id, 'admin' => $f['admin']->id, 'hold' => true]);
        $this->release($deleteDir, 'start');
        $this->until(fn () => is_file($deleteDir.'/holding'), 'deletion mutex', $deleteDir);
        [$report, $reportDir, $requester] = $this->start(['operation' => 'report-http',
            'match' => $f['match']->id, 'user' => $f['players'][0]->user_id]);
        $this->release($reportDir, 'start');
        $monitor = $this->monitor();
        $this->waiting($monitor, $requester, $blocker, $reportDir);
        $this->release($deleteDir, 'release');
        $delete = $this->outcome($deletion, $deleteDir);
        $writer = $this->outcome($report, $reportDir);
        $this->assertSame(204, $delete['http']);
        $this->assertSame(404, $writer['http']);
        $this->assertSame(['message' => 'No query results for model ['.Category::class.'] '.$f['category']->id], $writer['json']);
        $this->assertSame(Category::class, $writer['http_failure']['missing_model']);
        $this->assertSame([$f['category']->id], $writer['http_failure']['missing_ids']);
        $this->assertSame(0, $writer['commits']);
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM match_result_reports')->fetchColumn());
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM game_match_result_revisions')->fetchColumn());
        $this->assertFalse($writer['physical_active_on_exit']);
        fwrite(STDERR, "\nE6-M1 real report HTTP=404 after committed category DELETE; Category identity verified, no partial work.\n");
    }

    public static function missingCategoryLifecycleOperations(): array
    {
        return array_map(fn ($operation) => [$operation], ['officialize', 'officialize-cup', 'reopen-league', 'reopen-cup']);
    }

    #[DataProvider('missingCategoryLifecycleOperations')]
    public function test_official_lifecycle_waits_then_reports_the_missing_category(string $operation): void
    {
        // No historical official record is deleted to manufacture this race.
        // The category is eligible; missing-category detection precedes readiness.
        $f = $this->writerFixture();
        $this->assertLosingWriter($f, ['operation' => $operation, 'category' => $f['category']->id, 'user' => $f['admin']->id]);
    }

    public static function missingCategoryHttpOperations(): array
    {
        $cases = [];
        foreach (['report', 'admin', 'request', 'ensure', 'register', 'team', 'cup', 'cup-delete', 'cup-finals', 'officialize', 'officialize-cup'] as $operation) {
            foreach (['application/json', 'text/html'] as $accept) {
                $cases[$operation.'-'.$accept] = [$operation, $accept];
            }
        }

        return $cases;
    }

    #[DataProvider('missingCategoryHttpOperations')]
    public function test_real_writer_routes_preserve_typed_404_and_response_negotiation(string $operation, string $accept): void
    {
        $f = $this->writerFixture($operation === 'team' ? 'doubles' : 'singles');
        $category = $f['category']->id;
        $match = $f['match']->id;
        $user = in_array($operation, ['report', 'request'], true) ? $f['players'][0]->user_id : $f['admin']->id;
        $data = [];
        $method = 'POST';
        $route = match ($operation) {
            'report' => "/api/v1/matches/{$match}/submit-result",
            'request' => "/api/v1/matches/{$match}/request-reschedule",
            'admin' => "/admin/categories/{$category}/matches/{$match}",
            'ensure' => "/api/v1/admin/categories/{$category}/entries",
            'register' => "/admin/categories/{$category}/registrations",
            'team' => "/admin/categories/{$category}/teams",
            'cup' => "/admin/categories/{$category}/generate-cup",
            'cup-delete' => "/admin/categories/{$category}/cup",
            'cup-finals' => "/admin/categories/{$category}/generate-finals",
            'officialize' => "/admin/categories/{$category}/official-results/league/officialize",
            'officialize-cup' => "/admin/categories/{$category}/official-results/cup/officialize",
        };
        if ($operation === 'cup-delete') {
            $method = 'DELETE';
            app(GenerateCupService::class)->generateSemifinals($f['category']);
        } elseif ($operation === 'report') {
            $data = ['home_score' => 10, 'away_score' => 0, 'confirmed' => true];
        } elseif ($operation === 'admin') {
            $method = 'PATCH';
            $data = ['write_precondition' => AdministrativeMatchPrecondition::for($f['match']),
                'scheduled_date' => '2027-07-02', 'scheduled_time' => '17:00', 'venue_id' => $f['venue']->id,
                'status' => 'validated', 'home_score' => 10, 'away_score' => 0];
        } elseif ($operation === 'request') {
            $data = ['scheduled_date' => '2027-07-03', 'scheduled_time' => '18:00', 'venue_id' => $f['venue']->id];
        } elseif (in_array($operation, ['ensure', 'register'], true)) {
            $player = $operation === 'ensure' ? $this->registeredPlayer($f['category']) : Player::factory()->create();
            if ($operation === 'register') {
                $this->withApprovedChampionshipRequest($f['category'], $player);
            }
            $data = ['entry_type' => 'player', 'player_id' => $player->id];
        } elseif ($operation === 'team') {
            $data = ['name' => 'Pareja sin persistencia parcial',
                'front_player_id' => $this->registeredPlayer($f['category'])->id,
                'back_player_id' => $this->registeredPlayer($f['category'])->id];
        }
        $this->assertLosingWriter($f, ['operation' => 'writer-http', 'route' => $route, 'method' => $method,
            'data' => $data, 'accept' => $accept, 'user' => $user]);
    }

    private function assertLosingWriter(array $f, array $payload): void
    {
        $monitor = $this->monitor();
        $before = $this->snapshot($monitor);
        [$deletion, $deleteDir, $blocker] = $this->start(['operation' => 'delete', 'http' => 'api',
            'category' => $f['category']->id, 'admin' => $f['admin']->id, 'hold' => true]);
        $this->release($deleteDir, 'start');
        $this->until(fn () => is_file($deleteDir.'/holding'), 'deletion mutex', $deleteDir);
        [$process, $directory, $requester] = $this->start($payload);
        $this->release($directory, 'start');
        $this->waiting($monitor, $requester, $blocker, $directory, $f['category']->id);
        $this->assertSame($before, $this->snapshot($monitor));
        $this->release($deleteDir, 'release');
        $delete = $this->outcome($deletion, $deleteDir);
        $writer = $this->outcome($process, $directory);
        $this->assertSame(204, $delete['http']);
        if ($payload['operation'] === 'writer-http') {
            $this->assertSame('http', $writer['status']);
            $this->assertSame(404, $writer['http']);
            $this->assertSame(NotFoundHttpException::class, $writer['http_failure']['class']);
            $this->assertSame(Category::class, $writer['http_failure']['missing_model']);
            $this->assertSame([$f['category']->id], $writer['http_failure']['missing_ids']);
            $this->assertFalse($writer['leaks_sql_or_exception_details']);
            if ($payload['accept'] === 'application/json') {
                $this->assertSame(['message' => 'No query results for model ['.Category::class.'] '.$f['category']->id], $writer['json']);
            } else {
                $this->assertStringContainsString('text/html', $writer['content_type']);
                $this->assertNull($writer['json']);
            }
            $this->assertArrayNotHasKey('success', $writer['flash'] ?? []);
        } else {
            $this->assertSame('exception', $writer['status']);
            $this->assertSame(ModelNotFoundException::class, $writer['class']);
            $this->assertSame(Category::class, $writer['missing_model']);
            $this->assertSame([$f['category']->id], $writer['missing_ids']);
        }
        $this->assertSame(0, $writer['commits']);
        $this->assertSame(1, $writer['rollbacks']);
        $this->assertSame([], array_filter($writer['sql'], static fn ($sql) => preg_match('/^(delete|insert|update) /i', $sql)));
        $this->assertSame([], $writer['committed_snapshots']);
        $this->assertSame([], $writer['media_deletes']);
        $this->assertFalse($writer['physical_active_on_exit']);
        $this->assertSame(0, $writer['level_on_exit']);
        $this->assertSame(0, $writer['pending_records']);
        $this->assertSame(0, $writer['committed_records']);
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $f['category']->id)->fetchColumn());
        $this->assertNoPartialCascade($f['category']->id, $before, [], $monitor);
        foreach (['match_result_reports', 'game_match_result_revisions', 'category_entry_withdrawals', 'match_reschedule_requests', 'category_official_results'] as $table) {
            $this->assertSame([], $monitor->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), $table);
        }
        $this->assertSame(count($before['teams']), (int) $monitor->query('SELECT COUNT(*) FROM teams')->fetchColumn());
        fwrite(STDERR, "\nE6-M1 independent final ".json_encode($this->snapshot($monitor), JSON_THROW_ON_ERROR)."\n");
    }

    private function assertNoPartialCascade(int $category, array $before, array $writerSnapshots, PDO $observer): void
    {
        $state = $writerSnapshots === [] ? $before : end($writerSnapshots);
        foreach (['category_entries', 'category_registrations', 'rounds'] as $table) {
            $this->assertSame(0, (int) $observer->query("SELECT COUNT(*) FROM `{$table}` WHERE category_id={$category}")->fetchColumn(), $table);
        }
        $rounds = array_column(array_filter($state['rounds'], fn ($row) => (int) $row['category_id'] === $category), 'id');
        foreach ($state['game_matches'] as $match) {
            if (in_array($match['round_id'], $rounds)) {
                $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM game_matches WHERE id='.(int) $match['id'])->fetchColumn());
            }
        }
        foreach ($state['teams'] as $team) {
            if ((int) $team['category_id'] === $category) {
                $this->assertNull($observer->query('SELECT category_id FROM teams WHERE id='.(int) $team['id'])->fetchColumn());
                $this->assertSame(1, (int) $observer->query('SELECT COUNT(*) FROM teams WHERE id='.(int) $team['id'])->fetchColumn());
            }
        }
        // No additional team/member or historical row may survive a losing
        // writer merely because it committed nothing through the tracked PDO.
        foreach (['teams', 'team_members'] as $table) {
            $this->assertSame(count($state[$table]), (int) $observer->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn(), $table);
        }
        foreach (['game_match_result_revisions', 'match_result_reports', 'match_reschedule_requests',
            'category_entry_withdrawals', 'category_official_results'] as $table) {
            $this->assertEquals($state[$table], $observer->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), $table);
        }
        foreach (['players', 'users'] as $table) {
            foreach ($state[$table] ?? [] as $row) {
                $this->assertSame(1, (int) $observer->query("SELECT COUNT(*) FROM `{$table}` WHERE id=".(int) $row['id'])->fetchColumn());
            }
        }
        foreach ($state['team_members'] ?? [] as $member) {
            $actual = $observer->query('SELECT * FROM team_members WHERE id='.(int) $member['id'])->fetch(PDO::FETCH_ASSOC);
            $this->assertEquals($member, $actual);
        }
        foreach ($state['championship_registration_requests'] ?? [] as $request) {
            if ((int) $request['suggested_category_id'] === $category) {
                $request['suggested_category_id'] = null;
            }
            $this->assertEquals($request, $observer->query('SELECT * FROM championship_registration_requests WHERE id='.(int) $request['id'])->fetch(PDO::FETCH_ASSOC));
        }
    }

    private function assertEvidence(string $operation, int $category, PDO $observer): void
    {
        $table = match ($operation) {
            'report' => 'match_result_reports', 'admin', 'reset' => 'game_match_result_revisions',
            'withdraw' => 'category_entry_withdrawals', 'request', 'confirm' => 'match_reschedule_requests',
            'officialize', 'officialize-cup' => 'category_official_results', 'cup', 'cup-regenerate', 'cup-finals' => 'rounds',
            'league', 'league-regenerate' => 'league_generation_manifests',
        };
        $this->assertGreaterThan(0, (int) $observer->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn());
        if ($operation === 'reset') {
            $this->assertSame(['admin_set_result', 'admin_reset_result'], $observer->query('SELECT event_kind FROM game_match_result_revisions ORDER BY revision_sequence')->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($operation === 'cup-finals') {
            $this->assertSame(1, (int) $observer->query("SELECT COUNT(*) FROM rounds WHERE category_id={$category} AND stage='final'")->fetchColumn());
        }
    }

    private function assertLeagueOfficializationState(int $categoryId, array $before, array $after): void
    {
        $expectedOfficialRows = [
            'category_official_results' => 1,
            'category_official_result_sources' => 1,
            'category_official_result_participants' => 4,
            'category_official_league_rows' => 4,
            'category_official_result_match_snapshots' => 6,
        ];
        foreach ($expectedOfficialRows as $table => $count) {
            $this->assertSame([], $before[$table], $table);
            $this->assertCount($count, $after[$table], $table);
        }
        $this->assertSame(array_diff_key($before, $expectedOfficialRows), array_diff_key($after, $expectedOfficialRows));
        $official = $after['category_official_results'][0];
        $this->assertSame($categoryId, (int) $official['category_id']);
        $this->assertSame(1, (int) $official['version']);
        $this->assertSame('official', $official['status']);
        app(VerifyLeagueOfficialResult::class)->verify((int) $official['id'], LeagueOfficialSourceV2::SCHEMA);
    }

    private function assertCommittedRowsSurvive(array $snapshots, PDO $observer): void
    {
        $last = end($snapshots);
        foreach ($last as $table => $rows) {
            $this->assertEquals($rows, $observer->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), $table);
        }
    }

    private function monitor(): PDO
    {
        $monitor = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->assertIdentity(AncestorConcurrencyPdo::identity($monitor), 'root');

        return $monitor;
    }

    private function assertIdentity(array $identity, string $user): void
    {
        $this->assertSame('galotxas_testing', $identity['db']);
        $this->assertSame($user, explode('@', $identity['account'], 2)[0]);
        $this->assertSame(getenv('GALOTXAS_TEST_DB_HOSTNAME'), $identity['server']);
        $this->assertSame(3306, (int) $identity['port']);
        $this->assertMatchesRegularExpression('/^11\.4\..*MariaDB/i', $identity['version']);
    }

    private function snapshot(PDO $observer): array
    {
        $result = [];
        foreach (['categories', 'rounds', 'game_matches', 'category_entries', 'teams', 'category_registrations',
            'game_match_result_revisions', 'match_result_reports', 'match_reschedule_requests', 'category_entry_withdrawals', 'category_official_results',
            'players', 'users', 'team_members', 'championship_registration_requests'] as $table) {
            $result[$table] = $observer->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        }

        return $result;
    }

    private function start(array $payload): array
    {
        $directory = $this->directory.'/worker-'.count($this->workers);
        mkdir($directory, 0700);
        $this->directories[] = $directory;
        $worker = new Process([PHP_BINARY, base_path('tests/Support/CategoryDestructiveRaceWorker.php'), json_encode([
            ...$payload, 'directory' => $directory, 'media_root' => $this->directory.'/media',
        ], JSON_THROW_ON_ERROR)], base_path());
        $worker->setTimeout(35);
        $worker->start();
        $this->workers[] = $worker;
        $this->until(fn () => is_file($directory.'/ready'), 'worker ready', $directory);

        $identity = json_decode(file_get_contents($directory.'/ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIdentity($identity, 'galotxas_test');

        return [$worker, $directory, (int) $identity['connection']];
    }

    private function release(string $directory, string $signal): void
    {
        file_put_contents($directory.'/'.$signal, '1');
    }

    private function until(callable $condition, string $description, string $directory): void
    {
        $deadline = MonotonicDeadline::start(12);
        do {
            if ($condition()) {
                return;
            }
            if (is_file($directory.'/outcome')) {
                $this->fail($description.': premature exit '.file_get_contents($directory.'/outcome'));
            }
            usleep(100000);
        } while ($deadline->isBefore());
        $this->fail('Timeout: '.$description);
    }

    private function waiting(PDO $observer, int $requester, int $blocker, string $directory, ?int $categoryId = null): array
    {
        $this->assertNotSame($requester, $blocker);
        $this->assertNotContains((int) $observer->query('SELECT CONNECTION_ID()')->fetchColumn(), [$requester, $blocker]);
        $details = [];
        $this->until(function () use ($observer, $requester, $blocker, &$details): bool {
            $details = AncestorConcurrencyPdo::lockWaits($observer, $requester, $blocker);

            return $details !== [];
        }, "InnoDB wait {$requester} -> {$blocker}", $directory);
        if ($categoryId !== null) {
            $this->assertSame('`galotxas_testing`.`categories`', $details[0]['lock_table']);
            $this->assertSame($details[0]['lock_table'], $details[0]['blocking_table']);
            $this->assertSame('PRIMARY', $details[0]['lock_index']);
            $this->assertSame($details[0]['lock_index'], $details[0]['blocking_index']);
            $this->assertSame((string) $categoryId, $details[0]['lock_data']);
            $this->assertSame($details[0]['lock_data'], $details[0]['blocking_data']);
            $this->assertStringStartsWith('X', $details[0]['blocking_mode']);
        }
        fwrite(STDERR, "\nC1.1-C lock details ".json_encode($details, JSON_THROW_ON_ERROR)."\n");

        return $details[0];
    }

    private function outcome(Process $process, string $directory): array
    {
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $this->assertFalse($process->isRunning());
        $result = json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
        // Preserve full SQL order, evidence and physical transaction diagnostics.
        $root = getenv('E6_C11C_LOG_DIRECTORY');
        if ($root) {
            file_put_contents($root.'/race-'.bin2hex(random_bytes(8)).'.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
        fwrite(STDERR, "\nC1.1-C worker evidence ".json_encode($result, JSON_THROW_ON_ERROR)."\n");

        return $result;
    }
}
