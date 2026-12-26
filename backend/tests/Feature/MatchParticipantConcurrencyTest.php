<?php

namespace Tests\Feature;

use App\Exceptions\MatchParticipantTransactionInvalidatedException;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Models\Venue;
use App\Services\MatchParticipantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\CompetitionWriterActions;
use Tests\TestCase;

class MatchParticipantConcurrencyTest extends TestCase
{
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('independentOperations')]
    public function test_independent_categories_complete_after_overlapping_current_reads(string $first, string $second, string $mode): void
    {
        [$a, $b] = $this->interleavedFixtures();
        $payloads = [$this->prepare($a, $first, $mode), $this->prepare($b, $second, $mode)];
        $workers = [];
        try {
            foreach ($payloads as $payload) {
                $workers[] = $this->startWorker($payload);
            }
            foreach ($workers as [$process]) {
                $this->awaitInsert($process);
            }
            // Complete A while B still holds all its SELECT FOR UPDATE locks.
            // Under RR the old code cannot do this for the two empty-side writers.
            $workers[0][1]->write("go\n");
            $outcome = $this->finish($workers[0][0]);
            $this->assertSame('ok', $outcome['status'], json_encode($outcome));
            $workers[1][1]->write("go\n");
            $outcome = $this->finish($workers[1][0]);
            $this->assertSame('ok', $outcome['status'], json_encode($outcome));
        } finally {
            $this->stopWorkers($workers);
        }
        $this->assertFinalState($a, $first);
        $this->assertFinalState($b, $second);
        foreach ($payloads as $payload) {
            $expected = $mode === 'root' ? $payload['marker_name'] : 'Trabajo externo';
            $this->assertSame($expected, User::findOrFail($payload['marker_user'])->name);
        }
        $this->assertDatabaseCount('category_entry_withdrawals', 0);
        $this->assertDatabaseCount('category_entry_withdrawal_matches', 0);
    }

    public static function independentOperations(): array
    {
        $cases = [];
        foreach (['root', 'ambient-rc'] as $mode) {
            foreach ([['report', 'report'], ['request', 'request'], ['confirm', 'confirm'], ['request', 'confirm'], ['report', 'request']] as [$a, $b]) {
                $cases["$mode $a/$b"] = [$a, $b, $mode];
            }
        }

        return $cases;
    }

    #[DataProvider('emptySideWriters')]
    public function test_ambient_rr_deadlock_aborts_the_victim_entirely_with_a_fatal_exception(string $operation): void
    {
        [$a, $b] = $this->interleavedFixtures();
        $payloads = [$this->prepare($a, $operation, 'ambient-rr'), $this->prepare($b, $operation, 'ambient-rr')];
        $workers = [];
        try {
            foreach ($payloads as $payload) {
                $workers[] = $this->startWorker($payload);
            }
            foreach ($workers as [$process]) {
                $this->awaitInsert($process);
            }
            foreach ($workers as [, $input]) {
                $input->write("go\n");
            }
            // Pump both input pipes until BOTH statements have been released.
            // Waiting for only A could leave B's input buffered in the parent.
            $deadline = microtime(true) + 20;
            do {
                $running = false;
                foreach ($workers as [$process]) {
                    $running = $process->isRunning() || $running;
                }
                usleep(1_000);
            } while ($running && microtime(true) < $deadline);
            $this->assertFalse($running, 'Los workers no terminaron tras liberar ambos INSERT.');
            $outcomes = array_map(fn ($worker) => $this->finish($worker[0]), $workers);
        } finally {
            $this->stopWorkers($workers);
        }
        $this->assertCount(1, array_filter($outcomes, fn ($r) => $r['status'] === 'ok'));
        foreach ($outcomes as $i => $outcome) {
            $this->assertSame(0, $outcome['level']);
            $payload = $payloads[$i];
            if ($outcome['status'] === 'ok') {
                $this->assertFinalState([$a, $b][$i], $operation);
                $this->assertSame('Trabajo externo', User::findOrFail($payload['marker_user'])->name);
            } else {
                $this->assertSame(MatchParticipantTransactionInvalidatedException::class, $outcome['class']);
                $this->assertStringContainsString('transacción externa ha quedado invalidada', $outcome['message']);
                $this->assertContains(1213, $outcome['codes']);
                $this->assertSame($payload['marker_name'], User::findOrFail($payload['marker_user'])->name);
                $this->assertDatabaseMissing($this->tableFor($operation), ['game_match_id' => $payload['match']]);
                $this->assertSame('scheduled', GameMatch::findOrFail($payload['match'])->status->value);
            }
        }
    }

    public static function emptySideWriters(): array
    {
        return [['report'], ['request']];
    }

    #[DataProvider('operations')]
    public function test_external_success_is_still_rolled_back_by_its_owner(string $operation): void
    {
        $f = $this->writerFixture();
        $payload = $this->prepare($f, $operation, 'ambient-rr') + ['rollback' => true];
        $before = $this->writerSnapshot();
        $worker = $this->startWorker($payload);
        try {
            $this->awaitInsert($worker[0]);
            $worker[1]->write("go\n");
            $this->assertSame('ok', $this->finish($worker[0])['status']);
        } finally {
            $this->stopWorkers([$worker]);
        }
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame($payload['marker_name'], User::findOrFail($payload['marker_user'])->name);
    }

    public static function operations(): array
    {
        return [['report'], ['request'], ['confirm']];
    }

    #[DataProvider('operations')]
    public function test_same_category_serializes_and_rejects_a_genuine_conflict(string $operation): void
    {
        $f = $this->writerFixture();
        $payload = $this->prepare($f, $operation, 'root');
        DB::beginTransaction();
        CompetitionWriterActions::run($payload);
        if ($operation === 'request') {
            $payload['user'] = $f['players'][1]->user_id;
        }
        $worker = $this->startWorker($payload);
        try {
            $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
            $deadline = microtime(true) + 10;
            $waiting = false;
            do {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                    if ((int) $row->Id !== $connectionId && str_contains((string) $row->Info, 'from `categories`')
                        && str_contains((string) $row->Info, 'for update')) {
                        $waiting = true;
                        break;
                    }
                }
                if (! $waiting) {
                    usleep(10_000);
                }
            } while (! $waiting && $worker[0]->isRunning() && microtime(true) < $deadline);
            $this->assertTrue($waiting, $worker[0]->getOutput().$worker[0]->getErrorOutput());
            DB::commit();
            $outcome = $this->finish($worker[0]);
            $this->assertSame(InvalidArgumentException::class, $outcome['class']);
            $this->assertNotSame(MatchParticipantTransaction::CONFLICT_MESSAGE, $outcome['message']);
        } finally {
            $this->stopWorkers([$worker]);
        }
        $this->assertFinalState($f, $operation);
    }

    #[DataProvider('httpOperations')]
    public function test_real_lock_timeout_returns_root_422_or_propagates_ambient_fatal(string $operation, bool $ambient): void
    {
        $f = $this->writerFixture();
        $this->prepare($f, $operation, 'root');
        $before = $this->writerSnapshot();
        config(['database.connections.participant_blocker' => config('database.connections.'.config('database.default'))]);
        $blocker = DB::connection('participant_blocker');
        $blocker->beginTransaction();
        $blocker->table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $originalName = $f['admin']->name;
        try {
            if ($ambient) {
                DB::beginTransaction();
                $f['admin']->update(['name' => 'No debe persistir']);
            }
            $this->assertHttpConcurrencyFailure($f, $operation, $ambient, 1205);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame($originalName, $f['admin']->fresh()->name);
            $this->assertSame($before, $this->writerSnapshot());
        } finally {
            $blocker->rollBack();
            DB::purge('participant_blocker');
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    #[DataProvider('writeFailures')]
    public function test_partial_writes_roll_back_with_root_422_or_ambient_fatal(string $operation, bool $ambient, int $code): void
    {
        $f = $this->writerFixture();
        $this->prepare($f, $operation, 'root');
        $before = $this->writerSnapshot();
        if ($ambient) {
            DB::beginTransaction();
            DB::table('users')->where('id', $f['admin']->id)->update(['name' => 'No debe persistir']);
        }
        $originalName = $f['admin']->name;
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($operation, $code, &$fired): void {
            $target = $operation === 'request' ? 'insert into `match_reschedule_requests`' : 'update `game_matches`';
            if (! $fired && str_starts_with($sql, $target)) {
                $fired = true;
                // Deterministic failure at the write boundary; the real InnoDB
                // 1213 and Laravel wrapper are also exercised by the RR race.
                DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = {$code}, MESSAGE_TEXT = 'Concurrency failure'");
            }
        });
        $this->assertHttpConcurrencyFailure($f, $operation, $ambient, $code);
        $this->assertTrue($fired);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($originalName, $f['admin']->fresh()->name);
        $this->assertSame($before, $this->writerSnapshot());
    }

    public static function httpOperations(): array
    {
        $cases = [];
        foreach (['report', 'request', 'confirm'] as $operation) {
            foreach ([false, true] as $ambient) {
                $cases[] = [$operation, $ambient];
            }
        }

        return $cases;
    }

    public static function writeFailures(): array
    {
        $cases = [];
        foreach (self::httpOperations() as [$operation, $ambient]) {
            foreach ([1213, 1205] as $code) {
                $cases[] = [$operation, $ambient, $code];
            }
        }

        return $cases;
    }

    #[DataProvider('operations')]
    public function test_recoverable_domain_error_can_be_caught_without_invalidating_the_external_transaction(string $operation): void
    {
        $f = $this->writerFixture();
        $payload = $this->prepare($f, $operation, 'root');
        CompetitionWriterActions::run($payload);
        if ($operation === 'request') {
            $payload['user'] = $f['players'][1]->user_id;
        }
        $before = $this->writerSnapshot();
        $caught = false;
        DB::transaction(function () use ($f, $payload, &$caught): void {
            DB::table('users')->where('id', $f['admin']->id)->update(['name' => 'Trabajo previo']);
            try {
                CompetitionWriterActions::run($payload);
                $this->fail('Se esperaba un rechazo de dominio.');
            } catch (InvalidArgumentException $exception) {
                $caught = true;
                $this->assertNotSame(MatchParticipantTransaction::CONFLICT_MESSAGE, $exception->getMessage());
                $this->assertSame(1, DB::transactionLevel());
                $this->assertTrue(DB::connection()->getPdo()->inTransaction());
            }
            DB::table('users')->where('id', $payload['marker_user'])->update(['name' => 'Trabajo posterior']);
        });
        $this->assertTrue($caught);
        $this->assertSame('Trabajo previo', $f['admin']->fresh()->name);
        $this->assertSame('Trabajo posterior', User::findOrFail($payload['marker_user'])->name);
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame(0, DB::transactionLevel());
    }

    #[DataProvider('concurrencyCodes')]
    public function test_external_owner_catches_fatal_outside_the_operation_after_all_previous_writes_roll_back(int $code): void
    {
        $f = $this->writerFixture();
        $payload = $this->prepare($f, 'report', 'root');
        $before = $this->writerSnapshot();
        $adminName = $f['admin']->name;
        $continued = false;
        $this->injectReportWriteFailure($code);
        try {
            DB::transaction(function () use ($f, $payload, &$continued): void {
                DB::table('users')->where('id', $f['admin']->id)->update(['name' => 'Trabajo previo']);
                // A normal domain-error handler MUST NOT swallow invalidation.
                try {
                    CompetitionWriterActions::run($payload);
                } catch (InvalidArgumentException) {
                    $this->fail('El fatal no debe tratarse como un error de dominio.');
                }
                $continued = true;
                DB::table('users')->where('id', $payload['marker_user'])->update(['name' => 'No debe ejecutarse']);
            });
            $this->fail('La invalidación debe salir de la unidad externa.');
        } catch (MatchParticipantTransactionInvalidatedException $exception) {
            $this->assertFatalConcurrency($exception, $code);
        }
        $this->assertFalse($continued);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertSame($adminName, $f['admin']->fresh()->name);
        $this->assertSame($payload['marker_name'], User::findOrFail($payload['marker_user'])->name);
        $this->assertSame($before, $this->writerSnapshot());
    }

    #[DataProvider('concurrencyCodes')]
    public function test_ignoring_a_caught_fatal_can_still_autocommit_and_is_an_unsupported_caller_behavior(int $code): void
    {
        $f = $this->writerFixture();
        $payload = $this->prepare($f, 'report', 'root');
        $before = $this->writerSnapshot();
        $adminName = $f['admin']->name;
        $this->injectReportWriteFailure($code);
        DB::beginTransaction();
        DB::table('users')->where('id', $f['admin']->id)->update(['name' => 'Trabajo previo']);
        try {
            CompetitionWriterActions::run($payload);
            $this->fail('Se esperaba la invalidación.');
        } catch (MatchParticipantTransactionInvalidatedException $exception) {
            $this->assertFatalConcurrency($exception, $code);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse(DB::connection()->getPdo()->inTransaction());
            // Deliberately violate the contract: typing cannot prohibit this.
            DB::table('users')->where('id', $payload['marker_user'])->update(['name' => 'Autocommit indebido']);
        }
        $this->assertSame($adminName, $f['admin']->fresh()->name);
        $this->assertSame($before, $this->writerSnapshot());
        config(['database.connections.participant_observer' => config('database.connections.'.config('database.default'))]);
        try {
            $this->assertSame('Autocommit indebido', DB::connection('participant_observer')->table('users')->where('id', $payload['marker_user'])->value('name'));
        } finally {
            DB::purge('participant_observer');
        }
    }

    public static function concurrencyCodes(): array
    {
        return [[1205], [1213]];
    }

    private function injectReportWriteFailure(int $code): void
    {
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($code, &$fired): void {
            if (! $fired && str_starts_with($sql, 'update `game_matches`')) {
                $fired = true;
                DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = {$code}, MESSAGE_TEXT = 'Concurrency failure'");
            }
        });
    }

    private function assertHttpConcurrencyFailure(array $f, string $operation, bool $ambient, int $code): void
    {
        if (! $ambient) {
            $this->postOperation($f, $operation)->assertUnprocessable()
                ->assertExactJson(['message' => MatchParticipantTransaction::CONFLICT_MESSAGE, 'data' => null]);

            return;
        }
        // Production controllers catch only recoverable InvalidArgumentException.
        // An ambient fatal must escape them so an enclosing owner can abort.
        $this->withoutExceptionHandling();
        try {
            $this->postOperation($f, $operation);
            $this->fail('El controlador no debe absorber la invalidación externa como 422.');
        } catch (MatchParticipantTransactionInvalidatedException $exception) {
            $this->assertFatalConcurrency($exception, $code);
        }
    }

    private function assertFatalConcurrency(MatchParticipantTransactionInvalidatedException $exception, int $code): void
    {
        $this->assertNotInstanceOf(InvalidArgumentException::class, $exception);
        $this->assertStringContainsString('Debes abortar la operación completa', $exception->getMessage());
        $codes = [];
        for ($cause = $exception->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $codes[] = $cause->errorInfo[1] ?? null;
            }
        }
        $this->assertContains($code, $codes);
    }

    #[DataProvider('registrationModes')]
    public function test_independent_registration_controllers_complete_after_missing_entry_locking_reads(string $mode): void
    {
        $payloads = [$this->registrationPayload($mode), $this->registrationPayload($mode)];
        $workers = [];
        try {
            foreach ($payloads as $payload) {
                $workers[] = $this->startWorker($payload);
            }
            foreach ($workers as [$process]) {
                $this->awaitInsert($process);
            }
            foreach ($workers as [$process, $input]) {
                $input->write("go\n");
                $outcome = $this->finish($process);
                $this->assertSame('ok', $outcome['status'], json_encode($outcome));
                $this->assertSame(0, $outcome['level']);
            }
        } finally {
            $this->stopWorkers($workers);
        }
        $this->assertDatabaseCount('category_registrations', 2);
        $this->assertDatabaseCount('category_entries', 2);
        foreach ($payloads as $payload) {
            $this->assertDatabaseHas('category_registrations', [
                'category_id' => $payload['category'], 'player_id' => $payload['player'], 'status' => 'approved',
            ]);
            $this->assertDatabaseHas('category_entries', [
                'category_id' => $payload['category'], 'player_id' => $payload['player'],
                'entry_type' => 'player', 'team_id' => null, 'status' => 'approved',
            ]);
            $this->assertSame($mode === 'root' ? $payload['marker_name'] : 'Trabajo externo', User::findOrFail($payload['marker_user'])->name);
        }
    }

    public static function registrationModes(): array
    {
        return [['root'], ['ambient-rc']];
    }

    public function test_registration_keeps_external_rr_transaction_and_owner_rollback_atomic(): void
    {
        $payload = $this->registrationPayload('ambient-rr') + ['rollback' => true];
        $worker = $this->startWorker($payload);
        try {
            $this->awaitInsert($worker[0]);
            $worker[1]->write("go\n");
            $outcome = $this->finish($worker[0]);
            $this->assertSame('ok', $outcome['status'], json_encode($outcome));
            $this->assertSame(0, $outcome['level']);
        } finally {
            $this->stopWorkers([$worker]);
        }
        $this->assertDatabaseCount('category_registrations', 0);
        $this->assertDatabaseCount('category_entries', 0);
        $this->assertSame($payload['marker_name'], User::findOrFail($payload['marker_user'])->name);
    }

    private function registrationPayload(string $mode): array
    {
        $category = $this->categoryOfType('singles');
        $player = Player::factory()->create();
        $this->withApprovedChampionshipRequest($category, $player);
        $marker = User::factory()->create();

        return [
            'operation' => 'register', 'category' => $category->id, 'player' => $player->id,
            'mode' => $mode, 'marker_user' => $marker->id, 'marker_name' => $marker->name,
        ];
    }

    #[DataProvider('operations')]
    public function test_unrelated_database_failure_is_not_translated_and_restores_partial_writes(string $operation): void
    {
        $f = $this->writerFixture();
        $payload = $this->prepare($f, $operation, 'root');
        $before = $this->writerSnapshot();
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($operation, &$fired): void {
            $target = $operation === 'request' ? 'insert into `match_reschedule_requests`' : 'update `game_matches`';
            if (! $fired && str_starts_with($sql, $target)) {
                $fired = true;
                DB::statement("SIGNAL SQLSTATE '23000' SET MYSQL_ERRNO = 1452, MESSAGE_TEXT = 'Foreign key failure'");
            }
        });
        try {
            CompetitionWriterActions::run($payload);
            $this->fail('La excepción SQL debe propagarse.');
        } catch (QueryException $exception) {
            $this->assertSame(1452, $exception->errorInfo[1]);
        }
        $this->assertTrue($fired);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->writerSnapshot());
    }

    public function test_root_isolation_is_one_shot_and_ambient_rr_is_not_changed(): void
    {
        $a = $this->writerFixture();
        $b = $this->writerFixture(withMatch: false);
        $b['match'] = GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $b['category']->id])->id,
            'home_entry_id' => $b['entries'][0]->id, 'away_entry_id' => $b['entries'][1]->id,
            'scheduled_date' => null, 'venue_id' => null, 'status' => 'scheduled',
        ]);
        $config = config('database.connections.mariadb');
        $recordingPdo = new class("mysql:host={$config['host']};dbname={$config['database']}", $config['username'], $config['password']) extends \PDO
        {
            public array $sets = [];

            public function exec(string $statement): int|false
            {
                if (str_starts_with($statement, 'SET TRANSACTION')) {
                    $this->sets[] = $statement;
                }

                return parent::exec($statement);
            }
        };
        DB::connection()->setPdo($recordingPdo);
        $default = DB::selectOne('SELECT @@SESSION.tx_isolation AS value')->value;
        CompetitionWriterActions::run($this->writerPayload($a, 'report'));
        $this->assertSame(['SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], $recordingPdo->sets);
        $this->assertSame($default, DB::selectOne('SELECT @@SESSION.tx_isolation AS value')->value);
        $recordingPdo->sets = [];
        DB::beginTransaction();
        CompetitionWriterActions::run($this->writerPayload($b, 'report'));
        $this->assertSame([], $recordingPdo->sets);
        $this->assertSame(1, DB::transactionLevel());
        DB::rollBack();
        $this->assertDatabaseMissing('match_result_reports', ['game_match_id' => $b['match']->id]);
    }

    private function postOperation(array $f, string $operation): TestResponse
    {
        $user = $operation === 'confirm' ? $f['players'][1]->user : $f['players'][0]->user;
        $endpoint = match ($operation) {
            'report' => 'submit-result', 'request' => 'request-reschedule', 'confirm' => 'confirm-reschedule',
        };
        $payload = match ($operation) {
            'report' => ['home_score' => 10, 'away_score' => 0, 'confirmed' => true],
            'request' => ['scheduled_date' => '2027-07-03', 'scheduled_time' => '18:00', 'venue_id' => $f['venue']->id],
            'confirm' => [],
        };

        return $this->actingAs($user)->postJson('/api/v1/matches/'.$f['match']->id.'/'.$endpoint, $payload);
    }

    private function interleavedFixtures(): array
    {
        $a = $this->writerFixture();
        $b = $this->writerFixture(withMatch: false);
        // A1, B1, A2, B2: adjacent IDs do not identify the same category.
        $b['venue'] = Venue::factory()->create(['court_number' => 3]);
        $b['match'] = GameMatch::factory()->create([
            'round_id' => Round::factory()->create([
                'category_id' => $b['category']->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday',
            ])->id,
            'home_entry_id' => $b['entries'][0]->id, 'away_entry_id' => $b['entries'][1]->id,
            'status' => 'scheduled', 'venue_id' => $b['venue']->id, 'scheduled_date' => '2027-07-02 18:00:00',
        ]);
        foreach ([$a, $b] as $i => $f) {
            GameMatch::factory()->create([
                'round_id' => $f['match']->round_id, 'home_entry_id' => $f['entries'][2]->id,
                'away_entry_id' => $f['entries'][3]->id, 'status' => 'scheduled',
                'venue_id' => $f['venue']->id, 'scheduled_date' => '2027-07-04 '.(17 + $i).':00:00',
            ]);
        }
        $this->assertLessThan($b['match']->id, $a['match']->id);

        return [$a, $b];
    }

    private function prepare(array $f, string $operation, string $mode): array
    {
        if ($operation === 'confirm') {
            CompetitionWriterActions::run($this->writerPayload($f, 'request'));
        }
        $marker = User::factory()->create();

        return $this->writerPayload($f, $operation) + ['mode' => $mode, 'marker_user' => $marker->id, 'marker_name' => $marker->name];
    }

    private function tableFor(string $operation): string
    {
        return $operation === 'report' ? 'match_result_reports' : 'match_reschedule_requests';
    }

    private function assertFinalState(array $f, string $operation): void
    {
        $rows = DB::table($this->tableFor($operation))->where('game_match_id', $f['match']->id)->get();
        $this->assertCount($operation === 'confirm' ? 2 : 1, $rows);
        $this->assertSame([$operation === 'request' ? 'submitted' : 'validated'], $rows->pluck('status')->unique()->all());
        $match = $f['match']->fresh();
        $this->assertSame($operation === 'report' ? 'validated' : 'scheduled', $match->status->value);
        $this->assertSame($operation === 'report' ? 10 : null, $match->home_score);
        $this->assertSame($operation === 'report' ? $match->home_entry_id : null, $match->winner_entry_id);
        if ($operation === 'confirm') {
            $this->assertSame('2027-07-03 18:00:00', $match->scheduled_date->format('Y-m-d H:i:s'));
            $this->assertSame($f['venue']->id, $match->venue_id);
        }
    }

    private function startWorker(array $payload): array
    {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, base_path('tests/Support/MatchParticipantRaceWorker.php'), json_encode($payload, JSON_THROW_ON_ERROR)], base_path(), timeout: 25);
        $process->setInput($input);
        $process->start();

        return [$process, $input];
    }

    private function awaitInsert(Process $process): void
    {
        // Inspect buffered output as well: waitUntil's callback only receives
        // new chunks and could miss a marker drained during its initial poll.
        $deadline = microtime(true) + 10;
        do {
            $ready = str_contains($process->getOutput(), '"event":"before_insert"');
            if (! $ready) {
                usleep(1_000);
            }
        } while (! $ready && $process->isRunning() && microtime(true) < $deadline);
        $this->assertTrue($ready, $process->getOutput().$process->getErrorOutput());
    }

    private function finish(Process $process): array
    {
        $process->wait();
        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $lines = explode("\n", trim($process->getOutput()));
        $outcome = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('outcome', $outcome['event']);

        return $outcome;
    }

    private function stopWorkers(array $workers): void
    {
        foreach ($workers as [$process, $input]) {
            $input->close();
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
    }
}
