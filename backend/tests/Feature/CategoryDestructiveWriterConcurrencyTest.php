<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Player;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultService;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ItemNotFoundException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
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
        foreach (['report', 'admin', 'reset', 'withdraw', 'request', 'confirm', 'officialize', 'officialize-cup', 'league', 'league-regenerate', 'cup', 'cup-regenerate', 'cup-finals', 'cup-preparatory', 'cup-regenerate-preparatory', 'ensure', 'register', 'team'] as $operation) {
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
        $f = $this->writerFixture($operation === 'team' ? 'doubles' : 'singles');
        $payload = $this->writerPayload($f, $operation);
        $payload += ['category' => $f['category']->id];
        if ($operation === 'reset') {
            app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id, CarbonImmutable::parse('2027-07-02 17:00:00'),
                $f['venue']->id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
        } elseif ($operation === 'confirm') {
            app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id);
        } elseif ($operation === 'withdraw') {
            $payload['withdrawal'] = $this->withdrawalPayload($f);
        } elseif (str_starts_with($operation, 'officialize') || str_starts_with($operation, 'cup') && ! str_contains($operation, 'preparatory')) {
            // These fixtures intentionally carry league history. Separate
            // preparatory Cup cases exercise the supported all-zero ranking.
            $ready = $operation === 'officialize-cup' ? $this->createReadySinglesCup(4) : $this->createReadySinglesLeague(4);
            $f['category'] = $ready['category'];
            $payload['category'] = $ready['category']->id;
            $ready['category']->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
            $ready['category']->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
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
        if ($operation === 'cup-regenerate-preparatory') {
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
        $before = $this->snapshot($monitor);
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
        $this->waiting($monitor, $requester, $blocker, $secondDir);
        $this->assertSame($before, $this->snapshot($monitor), 'Neither transaction may publish before release');
        $this->release($firstDir, 'release');
        $firstResult = $this->outcome($first, $firstDir);
        $secondResult = $this->outcome($second, $secondDir);
        [$writer, $delete] = $writerFirst ? [$firstResult, $secondResult] : [$secondResult, $firstResult];
        $cupHistory = str_starts_with($operation, 'cup') && ! str_contains($operation, 'preparatory');
        $protectedInitially = in_array($operation, ['reset', 'confirm'], true) || str_starts_with($operation, 'officialize') || $cupHistory;
        $protectedAfterWriter = in_array($operation, ['report', 'admin', 'reset', 'withdraw', 'confirm'], true) || str_starts_with($operation, 'officialize') || $cupHistory;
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
            }
        } else {
            $this->assertSame('exception', $writer['status'], json_encode($writer));
            $this->assertSame(0, $writer['commits']);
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
        fwrite(STDERR, "\nC1.1-C {$operation}/{$http}/".($writerFirst ? 'writer-first' : 'delete-first')." connections={$writer['connection']},{$delete['connection']} deleted=".(int) $deleted."\n");
        fwrite(STDERR, "\nC1.1-C final ".json_encode($this->snapshot($monitor), JSON_THROW_ON_ERROR)."\n");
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

    public function test_known_m1_missing_category_gap_in_competing_report_http_is_nondestructive(): void
    {
        // Diagnostic reproduction, NOT an accepted 500 contract. The common
        // lock helper belongs to the separately authorized M-1 correction.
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
        $this->assertSame(500, $writer['http'], 'Known M-1: required future behavior is 404, not this observed 500');
        $this->assertSame(ItemNotFoundException::class, $writer['reported_exceptions'][0]['class']);
        $this->assertSame(0, $writer['commits']);
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM match_result_reports')->fetchColumn());
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM game_match_result_revisions')->fetchColumn());
        $this->assertFalse($writer['physical_active_on_exit']);
        fwrite(STDERR, "\nC1.1-C MEDIUM M-1 reproduced: real report HTTP=500 after committed category DELETE; required 404 remains gated.\n");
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
        };
        $this->assertGreaterThan(0, (int) $observer->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn());
        if ($operation === 'reset') {
            $this->assertSame(['admin_set_result', 'admin_reset_result'], $observer->query('SELECT event_kind FROM game_match_result_revisions ORDER BY revision_sequence')->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($operation === 'cup-finals') {
            $this->assertSame(1, (int) $observer->query("SELECT COUNT(*) FROM rounds WHERE category_id={$category} AND stage='final'")->fetchColumn());
        }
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
        return new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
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

        return [$worker, $directory, json_decode(file_get_contents($directory.'/ready'), true)['connection']];
    }

    private function release(string $directory, string $signal): void
    {
        file_put_contents($directory.'/'.$signal, '1');
    }

    private function until(callable $condition, string $description, string $directory): void
    {
        $deadline = microtime(true) + 12;
        do {
            if ($condition()) {
                return;
            }
            if (is_file($directory.'/outcome')) {
                $this->fail($description.': premature exit '.file_get_contents($directory.'/outcome'));
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        $this->fail('Timeout: '.$description);
    }

    private function waiting(PDO $observer, int $requester, int $blocker, string $directory): void
    {
        $this->assertNotSame($requester, $blocker);
        $this->until(function () use ($observer, $requester, $blocker): bool {
            $query = $observer->prepare('SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
            $query->execute([$requester, $blocker]);

            return (int) $query->fetchColumn() > 0;
        }, "InnoDB wait {$requester} -> {$blocker}", $directory);
        fwrite(STDERR, "\nC1.1-C verified wait {$requester} -> {$blocker}\n");
        $locks = $observer->prepare('SELECT r.trx_mysql_thread_id requester,b.trx_mysql_thread_id blocker,r.trx_query,rl.lock_table,rl.lock_index,rl.lock_mode,rl.lock_data FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id JOIN information_schema.INNODB_LOCKS rl ON rl.lock_id=w.requested_lock_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
        $locks->execute([$requester, $blocker]);
        $details = $locks->fetchAll(PDO::FETCH_ASSOC);
        $this->assertNotEmpty($details);
        fwrite(STDERR, "\nC1.1-C lock details ".json_encode($details, JSON_THROW_ON_ERROR)."\n");
    }

    private function outcome(Process $process, string $directory): array
    {
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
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
