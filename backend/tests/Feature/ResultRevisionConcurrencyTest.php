<?php

namespace Tests\Feature;

use App\Exceptions\StaleMatchWritePreconditionException;
use App\Exceptions\VenueOccupancyConflictException;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchWritePrecondition;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\LegacyResultFlow;
use Tests\Support\MonotonicDeadline;
use Tests\TestCase;

class ResultRevisionConcurrencyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private array $workers = [];

    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        foreach ($this->directories as $directory) {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        parent::tearDown();
    }

    #[DataProvider('c26Cases')]
    public function test_c26_commit_between_coordinates_and_category_uses_current_state(string $change, bool $ambient, bool $newToken): void
    {
        $f = $this->writerFixture();
        $requests = app(MatchRescheduleRequestService::class);
        if ($change === 'agreement' || $change === 'disagreement') {
            LegacyResultFlow::pending($f['match'], $f['players'][0]->user, 10, 0);
        } elseif ($change === 'confirmed-request') {
            $requests->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id);
        }
        $oldToken = AdministrativeMatchPrecondition::for($f['match']);
        DB::beginTransaction();
        DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        if ($newToken) {
            $this->change($f, $change);
        }
        $token = $newToken ? app(MatchWritePrecondition::class)->token($f['match']->fresh(['round.category.championship']), true) : $oldToken;
        [$worker, $directory] = $this->start([
            'action' => in_array($change, ['agreement', 'disagreement'], true) ? 'validate' : 'admin',
            'ambient' => $ambient, 'match' => $f['match']->id, 'user' => $f['admin']->id,
            'category' => $f['category']->id, 'venue' => $f['venue']->id, 'token' => $token,
        ]);
        $this->until(fn () => is_file($directory.'/coordinates'), 'coordinate read');
        $this->assertWaiting($directory);
        if (! $newToken) {
            $this->change($f, $change);
        }
        DB::commit();
        $worker->wait();
        $outcome = json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
        if ($newToken && $change !== 'disagreement') {
            $this->assertSame('ok', $outcome['status'], json_encode($outcome));
        } else {
            $this->assertSame('exception', $outcome['status']);
            $this->assertSame($newToken ? \InvalidArgumentException::class : StaleMatchWritePreconditionException::class, $outcome['class']);
        }
        DB::transaction(function () use ($f): void {
            $match = $f['match']->fresh(['round']);
            app(GameMatchResultRevisionWriter::class)->before($match);
        });
        $this->assertDatabaseCount('match_result_reports', in_array($change, ['agreement', 'disagreement'], true) ? 2 : 0);
        $events = DB::table('game_match_result_revisions')->orderBy('revision_sequence')->pluck('event_kind')->all();
        $expected = match ($change) {
            'agreement' => ['report_submitted', 'reports_agreed', ...($newToken ? ['admin_attribution_changed'] : [])],
            'disagreement' => ['report_submitted', 'reports_disagreed'],
            default => [],
        };
        $this->assertSame($expected, $events);
    }

    public static function c26Cases(): iterable
    {
        foreach (['agreement', 'disagreement', 'request', 'confirmed-request'] as $change) {
            foreach ([false, true] as $newToken) {
                yield "$change root new=$newToken" => [$change, false, $newToken];
                if (in_array($change, ['agreement', 'disagreement'], true)) {
                    yield "$change RR new=$newToken" => [$change, true, $newToken];
                }
            }
        }
    }

    #[DataProvider('simultaneousReports')]
    public function test_simultaneous_first_results_validate_once_and_never_open_a_dispute(bool $agree): void
    {
        $f = $this->writerFixture();
        [$first, $second] = $f['players'];
        $outcomes = $this->compete($f, [
            ['action' => 'report', 'user' => $first->user_id, 'home' => 10, 'away' => 0],
            ['action' => 'report', 'user' => $second->user_id, 'home' => $agree ? 10 : 0, 'away' => $agree ? 0 : 10],
        ], 'Este partido no admite nuevos reportes.');
        $this->assertSame(['report_submitted'], DB::table('game_match_result_revisions')->pluck('event_kind')->all());
        $author = $outcomes[0]['status'] === 'ok' ? $first->user_id : $second->user_id;
        $match = $f['match']->fresh();
        $this->assertSame(['validated', $author, $author], [$match->status->value, $match->submitted_by, $match->validated_by]);
        $this->assertSame([$author], DB::table('match_result_reports')->pluck('user_id')->all());
    }

    public function test_members_of_the_same_pair_establish_only_one_result(): void
    {
        $f = $this->writerFixture('doubles');
        $members = $f['entries'][0]->team->players;
        $this->compete($f, [
            ['action' => 'report', 'user' => $members[0]->user_id, 'home' => 12, 'away' => 0],
            ['action' => 'report', 'user' => $members[1]->user_id, 'home' => 12, 'away' => 1],
        ], 'Este partido no admite nuevos reportes.');
        $this->assertDatabaseCount('match_result_reports', 1);
        $this->assertDatabaseCount('game_match_result_revisions', 1);
    }

    public function test_members_of_the_same_pair_open_only_one_dispute(): void
    {
        $f = $this->writerFixture('doubles');
        app(MatchResultReportService::class)->submitReport($f['match'], $f['entries'][0]->team->players[0]->user, 12, 0, confirmed: true);
        $members = $f['entries'][1]->team->players;
        $this->compete($f, [
            ['action' => 'dispute', 'user' => $members[0]->user_id, 'home' => 0, 'away' => 12],
            ['action' => 'dispute', 'user' => $members[1]->user_id, 'home' => 1, 'away' => 12],
        ], 'Tu lado ya ha enviado un reporte para este partido.');
        $rows = DB::table('game_match_result_revisions')->orderBy('revision_sequence')->get();
        $this->assertSame(['report_submitted', 'reports_disagreed'], $rows->pluck('event_kind')->all());
        $this->assertSame($rows[0]->revision_digest, $rows[1]->previous_revision_digest);
        $this->assertSame($rows[0]->after_state_payload, $rows[1]->before_state_payload);
        $this->assertDatabaseCount('match_result_reports', 2);
    }

    /** Both workers wait for the category mutex; exactly one may write. */
    private function compete(array $f, array $payloads, string $rejection): array
    {
        DB::beginTransaction();
        DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        $processes = [];
        foreach ($payloads as $payload) {
            [$worker, $directory] = $this->start([...$payload, 'match' => $f['match']->id]);
            $this->until(fn () => is_file($directory.'/coordinates'), 'report coordinates');
            $this->assertWaiting($directory);
            $processes[] = [$worker, $directory];
        }
        DB::commit();
        $outcomes = [];
        foreach ($processes as [$worker, $directory]) {
            $worker->wait();
            $outcomes[] = json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
        }
        $this->assertSame(['exception', 'ok'], collect($outcomes)->pluck('status')->sort()->values()->all());
        $this->assertSame([$rejection], collect($outcomes)->pluck('message')->filter()->values()->all());

        return $outcomes;
    }

    public static function simultaneousReports(): array
    {
        return [[true], [false]];
    }

    public function test_two_administrators_using_the_same_token_have_exactly_one_success(): void
    {
        $f = $this->writerFixture();
        $f['match']->update(['status' => 'submitted', 'home_score' => 10, 'away_score' => 0]);
        $token = AdministrativeMatchPrecondition::for($f['match']);
        DB::beginTransaction();
        DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        $workers = [];
        foreach ([0, 1] as $index) {
            [$worker, $directory] = $this->start(['action' => 'validate', 'match' => $f['match']->id, 'user' => $f['admin']->id, 'token' => $token]);
            $this->until(fn () => is_file($directory.'/coordinates'), 'admin coordinates');
            $this->assertWaiting($directory);
            $workers[] = [$worker, $directory];
        }
        DB::commit();
        $outcomes = [];
        foreach ($workers as [$worker, $directory]) {
            $worker->wait();
            $outcomes[] = json_decode(file_get_contents($directory.'/outcome'), true);
        }
        $this->assertCount(1, array_filter($outcomes, fn ($r) => $r['status'] === 'ok'));
        $this->assertCount(1, array_filter($outcomes, fn ($r) => ($r['class'] ?? null) === StaleMatchWritePreconditionException::class));
        $this->assertDatabaseCount('game_match_result_revisions', 1);
    }

    public function test_get_uses_one_snapshot_and_does_not_block_a_report(): void
    {
        $f = $this->writerFixture();
        $old = AdministrativeMatchPrecondition::for($f['match']);
        $fired = false;
        $queries = [];
        $connection = DB::connection();
        $original = $connection->getEventDispatcher();
        $dispatcher = new Dispatcher;
        $dispatcher->listen(QueryExecuted::class, function ($event) use (&$fired, &$queries, $f): void {
            $queries[] = $event->sql;
            if (! $fired && str_contains($event->sql, 'from `game_matches`')) {
                $fired = true;
                [$worker, $directory] = $this->start(['action' => 'report', 'match' => $f['match']->id, 'user' => $f['players'][0]->user_id, 'home' => 10, 'away' => 0]);
                $worker->wait();
                $this->assertSame(['status' => 'ok'], json_decode(file_get_contents($directory.'/outcome'), true));
            }
        });
        $connection->setEventDispatcher($dispatcher);
        try {
            $form = app(MatchWritePrecondition::class)->form($f['match']->id, ['resultReports']);
        } finally {
            $connection->setEventDispatcher($original);
        }
        $this->assertTrue($fired);
        $this->assertSame($old, $form->writePrecondition);
        $this->assertSame('scheduled', $form->match->status->value);
        $this->assertCount(0, $form->match->resultReports);
        $this->assertSame([], array_filter($queries, fn ($sql) => str_contains($sql, 'for update')));
        $this->assertNotSame($old, AdministrativeMatchPrecondition::for($f['match']));
    }

    #[DataProvider('modalityWriters')]
    public function test_modality_change_waits_and_remains_rejected_without_championship_shared_locks(string $operation): void
    {
        $f = $this->writerFixture();
        $withdrawal = $operation === 'withdrawal' ? $this->withdrawalPayload($f) : null;
        DB::beginTransaction();
        DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        [$worker, $directory] = $this->start(['action' => 'type', 'match' => $f['match']->id, 'user' => $f['admin']->id]);
        $this->assertWaiting($directory);
        if ($operation === 'withdrawal') {
            $this->withdraw($withdrawal);
        } else {
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
        }
        DB::commit();
        $worker->wait();
        $outcome = json_decode(file_get_contents($directory.'/outcome'), true);
        $this->assertSame(ValidationException::class, $outcome['class']);
        $this->assertSame('singles', $f['category']->championship->fresh()->type->value);
        $this->assertDatabaseCount('game_match_result_revisions', 1);
    }

    public static function modalityWriters(): array
    {
        return [['report'], ['withdrawal']];
    }

    public function test_admin_occupancy_sees_a_cross_category_commit_after_initial_coordinate_read(): void
    {
        $f = $this->writerFixture();
        $other = $this->writerFixture(withMatch: false);
        $token = AdministrativeMatchPrecondition::for($f['match']);
        DB::beginTransaction();
        DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        [$worker, $directory] = $this->start(['action' => 'admin', 'match' => $f['match']->id, 'user' => $f['admin']->id,
            'category' => $f['category']->id, 'venue' => $f['venue']->id, 'scheduled' => '2027-07-02 18:00:00', 'token' => $token]);
        $this->until(fn () => is_file($directory.'/coordinates'), 'occupancy coordinates');
        $this->assertWaiting($directory);
        // Different start avoids relying on the equal-start UNIQUE constraint:
        // the current RC occupancy probe must detect the overlapping interval.
        $round = Round::factory()->create(['category_id' => $other['category']->id]);
        GameMatch::factory()->create(['round_id' => $round->id, 'home_entry_id' => $other['entries'][0]->id,
            'away_entry_id' => $other['entries'][1]->id, 'status' => 'scheduled', 'venue_id' => $f['venue']->id,
            'scheduled_date' => '2027-07-02 18:30:00']);
        DB::commit();
        $worker->wait();
        $outcome = json_decode(file_get_contents($directory.'/outcome'), true);
        $this->assertSame(VenueOccupancyConflictException::class, $outcome['class']);
        $this->assertSame('2027-07-02 17:00:00', $f['match']->fresh()->scheduled_date->format('Y-m-d H:i:s'));
        $this->assertDatabaseCount('game_match_result_revisions', 0);
    }

    private function change(array $f, string $change): void
    {
        match ($change) {
            'agreement' => app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][1]->user, 10, 0),
            'disagreement' => app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][1]->user, 0, 10),
            'request' => app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id),
            'confirmed-request' => app(MatchRescheduleRequestService::class)->confirmRequest($f['match'], $f['players'][1]->user),
        };
    }

    private function start(array $payload): array
    {
        $directory = sys_get_temp_dir().'/result-revision-race-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->directories[] = $directory;
        $worker = new Process([PHP_BINARY, base_path('tests/Support/ResultRevisionRaceWorker.php'), json_encode([...$payload, 'directory' => $directory], JSON_THROW_ON_ERROR)], base_path());
        $worker->setTimeout(20);
        $worker->start();
        $this->workers[] = $worker;

        return [$worker, $directory];
    }

    private function assertWaiting(string $directory): void
    {
        $this->until(fn () => is_file($directory.'/connection'), 'connection id');
        $id = (int) json_decode(file_get_contents($directory.'/connection'));
        $this->assertSame('test-db', config('database.connections.mariadb.host'));
        $monitor = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $this->until(function () use ($monitor, $id): bool {
            $query = $monitor->prepare('SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX t ON t.trx_id = w.requesting_trx_id WHERE t.trx_mysql_thread_id = ?');
            $query->execute([$id]);

            return (int) $query->fetchColumn() > 0;
        }, 'actual InnoDB category lock wait; outcome '.(is_file($directory.'/outcome') ? file_get_contents($directory.'/outcome') : 'pending'));
        // Observational evidence after the original COUNT predicate succeeds.
        // These rows never determine whether the harness may proceed.
        try {
            $query = $monitor->prepare('SELECT r.trx_mysql_thread_id requester,b.trx_mysql_thread_id blocker,r.trx_isolation_level requester_isolation,b.trx_isolation_level blocker_isolation,l.lock_table,l.lock_index,l.lock_mode FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id WHERE r.trx_mysql_thread_id=?');
            $query->execute([$id]);
            fwrite(STDERR, "\nH2-INNODB ".json_encode(['requester' => $id,
                'observer' => (int) $monitor->query('SELECT CONNECTION_ID()')->fetchColumn(),
                'rows' => $query->fetchAll(PDO::FETCH_ASSOC)], JSON_THROW_ON_ERROR)."\n");
        } catch (\Throwable $diagnostic) {
            $this->recorderFailure($diagnostic);
        }
        $this->addToAssertionCount(1);
    }

    private function until(callable $condition, string $description): void
    {
        $deadline = MonotonicDeadline::start(10);
        do {
            if ($condition()) {
                $this->deadlineTiming($deadline, $description);

                return;
            }
            // InnoDB information_schema snapshots are cached briefly. Give the
            // monitor time to refresh; success still requires the actual lock row.
            usleep(150000);
        } while ($deadline->isBefore());
        $this->fail('Timeout: '.$description.$this->deadlineTiming($deadline, $description));
    }

    private function deadlineTiming(MonotonicDeadline $deadline, string $description): string
    {
        try {
            $elapsed = $deadline->elapsedSeconds();
            $timing = $deadline->snapshot();
            fwrite(STDERR, "\nH2-WAIT ".json_encode(['description' => explode('; outcome ', $description, 2)[0], 'pid' => getmypid(),
                'clock' => $timing], JSON_THROW_ON_ERROR)."\n");

            return '; monotonic='.$elapsed.'s; wall='.$timing['wall_elapsed_seconds'].'s';
        } catch (\Throwable $diagnostic) {
            $this->recorderFailure($diagnostic);

            return '';
        }
    }

    private function recorderFailure(\Throwable $diagnostic): void
    {
        try {
            @fwrite(STDERR, "\nH2-RECORDER-FAILURE ".$diagnostic::class."\n");
        } catch (\Throwable) {
            // Diagnostics cannot hide an assertion or change its result.
        }
    }
}
