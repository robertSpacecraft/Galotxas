<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\Team;
use App\Models\User;
use App\Services\CategoryEntryService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\CompetitionWriterActions;
use Tests\Support\MonotonicDeadline;
use Tests\TestCase;

class CompetitionWithdrawalWriterConcurrencyTest extends TestCase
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

    #[DataProvider('writers')]
    public function test_withdrawal_first_serializes_real_writers_with_a_stale_external_snapshot(string $type, string $operation): void
    {
        $f = $this->writerFixture($type);
        if ($operation === 'confirm') {
            // Completed pre-withdrawal rescheduling is evidence we can preserve.
            CompetitionWriterActions::run($this->writerPayload($f, 'request'));
            CompetitionWriterActions::run($this->writerPayload($f, 'confirm'));
        }
        $withdrawal = $this->withdrawalPayload($f);
        DB::beginTransaction();
        $this->withdraw($withdrawal);
        $before = $this->writerSnapshot();
        $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', $this->writerPayload($f, $operation));
        $this->assertSame('exception', $outcome['status']);
        $this->assertSame(InvalidArgumentException::class, $outcome['class']);
        $this->assertStringContainsString('retirada', $outcome['message']);
        $this->assertSame($before, $this->writerSnapshot());
    }

    #[DataProvider('writers')]
    public function test_writer_first_invalidates_withdrawal_preview_using_real_services(string $type, string $operation): void
    {
        $f = $this->writerFixture($type);
        $target = app(MatchResultService::class)->getTargetScore($f['match']);
        if ($operation === 'validate') {
            $f['match']->update(['status' => 'submitted', 'home_score' => $target, 'away_score' => 0]);
        } elseif ($operation === 'conflict') {
            $reports = app(MatchResultReportService::class);
            $reports->submitReport($f['match'], $f['players'][0]->user, $target, 0);
            $reports->submitReport($f['match'], $f['players'][1]->user, 0, $target);
        } elseif ($operation === 'confirm') {
            CompetitionWriterActions::run($this->writerPayload($f, 'request'));
        }
        $withdrawal = $this->withdrawalPayload($f);
        if ($operation !== 'admin') {
            DB::beginTransaction();
        }
        CompetitionWriterActions::run($this->writerPayload($f, $operation));
        if ($operation === 'admin') {
            // The service now owns its root. Hold the category after its commit
            // while the withdrawal revalidates the original, obsolete preview.
            DB::beginTransaction();
            DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        }
        $before = $this->writerSnapshot();
        $outcome = $this->race('CategoryEntryWithdrawalRaceWorker.php', $withdrawal, 'ambient');
        $this->assertSame('exception', $outcome['status']);
        $this->assertSame(CategoryEntryIntegrityException::class, $outcome['class']);
        $this->assertStringContainsString('previsualización ha caducado', $outcome['message']);
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame(0, CategoryEntryWithdrawal::count());
        $this->assertSame(0, CategoryEntryWithdrawalMatch::count());
    }

    public static function writers(): array
    {
        $cases = [];
        foreach (['singles', 'doubles'] as $type) {
            foreach (['admin', 'validate', 'conflict', 'report', 'request', 'confirm'] as $operation) {
                $cases["$type $operation"] = [$type, $operation];
            }
        }

        return $cases;
    }

    #[DataProvider('generationOrders')]
    public function test_fixture_generation_and_withdrawal_serialize_in_both_orders(string $operation, bool $withdrawalFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $withdrawal = $this->withdrawalPayload($f);
        $writer = ['operation' => $operation, 'category' => $f['category']->id];
        if ($operation === 'cup' && ! $withdrawalFirst) {
            $this->cupGenerationBeforeWithdrawal($writer, $withdrawal);

            return;
        }
        DB::beginTransaction();
        if ($withdrawalFirst) {
            $this->withdraw($withdrawal);
            $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', $writer);
            if ($operation === 'league') {
                $this->assertSame(['status' => 'ok'], $outcome);
                $this->assertDatabaseMissing('game_matches', ['home_entry_id' => $f['entries'][0]->id]);
                $this->assertDatabaseMissing('game_matches', ['away_entry_id' => $f['entries'][0]->id]);
                $this->assertDatabaseCount('game_matches', 3);
            } else {
                $this->assertSame(InvalidArgumentException::class, $outcome['class']);
                $this->assertStringContainsString('retirada', $outcome['message']);
                $this->assertDatabaseCount('game_matches', 0);
            }
        } else {
            CompetitionWriterActions::run($writer);
            $before = $this->writerSnapshot();
            $outcome = $this->race('CategoryEntryWithdrawalRaceWorker.php', $withdrawal, 'ambient');
            $this->assertSame(CategoryEntryIntegrityException::class, $outcome['class']);
            $this->assertSame($before, $this->writerSnapshot());
        }
    }

    public static function generationOrders(): array
    {
        return [['league', true], ['league', false], ['cup', true], ['cup', false]];
    }

    #[DataProvider('participantWriters')]
    public function test_stale_participant_writers_cannot_reactivate_or_delete_a_withdrawn_identity(string $operation): void
    {
        $f = $this->writerFixture($operation === 'delete-team' ? 'doubles' : 'singles', false);
        $payload = ['operation' => $operation, 'category' => $f['category']->id,
            'player' => $f['players'][0]->id, 'team' => $f['entries'][0]->team_id];
        DB::beginTransaction();
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->writerSnapshot();
        $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', $payload);
        $this->assertSame($operation === 'ensure' ? CategoryEntryIntegrityException::class : CompetitiveHistoryDeletionBlockedException::class, $outcome['class']);
        $this->assertSame($before, $this->writerSnapshot());
    }

    public static function participantWriters(): array
    {
        return [['ensure'], ['delete-entry'], ['delete-team']];
    }

    #[DataProvider('rollbackWriters')]
    public function test_rollback_of_first_writer_leaves_withdrawal_atomic_and_digest_valid(string $operation): void
    {
        $f = $this->writerFixture();
        $withdrawal = $this->withdrawalPayload($f);
        DB::beginTransaction();
        CompetitionWriterActions::run($this->writerPayload($f, $operation));
        $outcome = $this->race('CategoryEntryWithdrawalRaceWorker.php', $withdrawal, 'ambient', rollback: true);
        $this->assertSame('ok', $outcome['status']);
        $this->assertSame('withdrawn', $f['entries'][0]->fresh()->status);
        $this->assertSame('cancelled', $f['match']->fresh()->status->value);
        $this->assertDatabaseCount('match_result_reports', 0);
        $this->assertDatabaseCount('match_reschedule_requests', 0);
        $this->assertDatabaseCount('category_entry_withdrawals', 1);
        $this->assertDatabaseCount('category_entry_withdrawal_matches', 1);
    }

    public static function rollbackWriters(): array
    {
        return [['report'], ['request']];
    }

    public function test_rollback_of_withdrawal_allows_waiting_report_and_removes_all_evidence(): void
    {
        $f = $this->writerFixture();
        DB::beginTransaction();
        $this->withdraw($this->withdrawalPayload($f));
        $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', $this->writerPayload($f, 'report'), rollback: true);
        $this->assertSame(['status' => 'ok'], $outcome);
        $this->assertSame('approved', $f['entries'][0]->fresh()->status);
        $this->assertSame('submitted', $f['match']->fresh()->status->value);
        $this->assertDatabaseCount('match_result_reports', 1);
        $this->assertDatabaseCount('category_entry_withdrawals', 0);
        $this->assertDatabaseCount('category_entry_withdrawal_matches', 0);
    }

    public function test_waiting_preliminary_writer_updates_the_current_request_instead_of_a_stale_snapshot(): void
    {
        $f = $this->writerFixture();
        $payload = $this->writerPayload($f, 'request');
        DB::beginTransaction();
        CompetitionWriterActions::run($payload + ['comment' => 'Primera propuesta']);
        $id = DB::table('match_reschedule_requests')->sole()->id;
        $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', $payload);
        $this->assertSame(['status' => 'ok'], $outcome);
        $this->assertDatabaseCount('match_reschedule_requests', 1);
        $this->assertDatabaseHas('match_reschedule_requests', ['id' => $id, 'comment' => 'Solicitud conservada']);
    }

    public function test_team_creation_rechecks_memberships_created_and_withdrawn_after_its_snapshot(): void
    {
        $f = $this->writerFixture('doubles', false);
        $partner = $f['entries'][0]->team->players->firstWhere('id', '!=', $f['players'][0]->id);
        $newPartner = $this->registeredPlayer($f['category']);
        DB::transaction(function () use ($f): void {
            $entries = app(CategoryEntryService::class);
            $lock = $entries->lockForParticipantMutation($f['category']);
            $entries->deleteForTeam($lock, $f['entries'][0]->team_id);
            Team::findOrFail($f['entries'][0]->team_id)->delete();
        });
        DB::beginTransaction();
        // The first actual admin writer creates a team, then withdrawal confirms
        // in the same outer transaction. The rival snapshot has seen neither.
        CompetitionWriterActions::run(['operation' => 'team', 'category' => $f['category']->id,
            'player' => $f['players'][0]->id, 'partner' => $partner->id]);
        $f['entries'][0] = CategoryEntry::query()->where('category_id', $f['category']->id)->latest('id')->firstOrFail();
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->writerSnapshot();
        $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', [
            'operation' => 'team', 'category' => $f['category']->id,
            'player' => $f['players'][0]->id, 'partner' => $newPartner->id,
        ]);
        $this->assertSame(InvalidArgumentException::class, $outcome['class']);
        $this->assertStringContainsString('ya pertenecen', $outcome['message']);
        $this->assertSame($before, $this->writerSnapshot());
    }

    public function test_user_deletion_cannot_erase_preserved_authorship_hidden_by_a_stale_snapshot(): void
    {
        $f = $this->writerFixture();
        $resultAuthor = $f['admin'];
        $writer = $this->writerPayload($f, 'admin');
        // Keep the withdrawal actor distinct: RESTRICT on that actor must not
        // accidentally mask the live result's SET NULL vulnerability.
        $f['admin'] = User::factory()->admin()->create(['active' => true]);
        CompetitionWriterActions::run($writer);
        DB::beginTransaction();
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->writerSnapshot();
        $outcome = $this->race('CompetitionWithdrawalWriterRaceWorker.php', [
            'operation' => 'delete-user', 'user' => $resultAuthor->id,
        ]);
        $this->assertSame(CompetitiveHistoryDeletionBlockedException::class, $outcome['class']);
        $this->assertDatabaseHas('users', ['id' => $resultAuthor->id]);
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame($resultAuthor->id, $f['match']->fresh()->validated_by);
    }

    /** B2 Cup only. NOT_RUN; physical wait observed before its root can commit. */
    private function cupGenerationBeforeWithdrawal(array $writer, array $withdrawal): void
    {
        $pdo = new AncestorConcurrencyPdo;
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $blocker = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $process = new Process([PHP_BINARY, base_path('tests/Support/CategoryEntryWithdrawalRaceWorker.php'),
            json_encode($withdrawal, JSON_THROW_ON_ERROR), 'ambient'], base_path(), timeout: 30);
        $inserted = 0;
        $pdo->afterStatement = function (string $sql) use (&$inserted, $pdo, $observer, $blocker, $process): void {
            if (! str_starts_with($sql, 'insert into `game_matches`') || ++$inserted !== 2) {
                return;
            }
            $pdo->afterStatement = null;
            $process->start();
            $deadline = MonotonicDeadline::start(10);
            do {
                $waits = $observer->query('SELECT r.trx_mysql_thread_id AS requester, b.trx_mysql_thread_id AS blocker, l.lock_table, l.lock_index, l.lock_mode
                    FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id
                    JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id
                    JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id
                    WHERE b.trx_mysql_thread_id='.(int) $blocker)->fetchAll(PDO::FETCH_ASSOC);
                foreach ($waits as $wait) {
                    if (str_contains($wait['lock_table'], 'categories')) {
                        $this->assertNotSame((int) $wait['requester'], $blocker);
                        $this->assertSame('PRIMARY', $wait['lock_index']);

                        return;
                    }
                }
                usleep(150000);
            } while ($deadline->isBefore() && $process->isRunning());
            $this->fail('No physical Cup/withdrawal wait observed');
        };
        try {
            CompetitionWriterActions::run($writer);
            $before = $this->writerSnapshot();
            $process->wait();
            $this->assertTrue($process->isSuccessful());
            $outcome = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(CategoryEntryIntegrityException::class, $outcome['class']);
            $this->assertSame($before, $this->writerSnapshot());
            $this->assertSame(1, $pdo->commits);
            $this->assertFalse($pdo->inTransaction());
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
    }

    private function race(string $worker, array $payload, string $mode = '', bool $rollback = false): array
    {
        $process = new Process([PHP_BINARY, base_path('tests/Support/'.$worker), json_encode($payload, JSON_THROW_ON_ERROR), $mode], base_path(), timeout: 30);
        try {
            $process->start();
            $ownConnection = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
            $deadline = microtime(true) + 15;
            $waiting = false;
            while (microtime(true) < $deadline && $process->isRunning() && ! $waiting) {
                foreach (DB::select('SHOW FULL PROCESSLIST') as $row) {
                    if ((int) $row->Id !== $ownConnection
                        && str_contains(strtolower((string) $row->Info), 'from `categories`')
                        && str_contains(strtolower((string) $row->Info), 'for update')) {
                        $waiting = true;
                        break;
                    }
                }
                if (! $waiting) {
                    usleep(20_000);
                }
            }
            $this->assertTrue($waiting, 'No category-first wait observed: '.$process->getOutput().$process->getErrorOutput());
            if ($rollback) {
                DB::rollBack();
            } else {
                DB::commit();
            }
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
    }
}
