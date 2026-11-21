<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Models\Venue;
use App\Services\CompetitionHistory\CompetitionDestructionScope as Scope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\MatchResultReportService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\TestCase;

class CompetitiveHistoryConcurrencyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesResultRevisionFixtures;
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

    private function monitor(): PDO
    {
        $this->assertSame('test-db', config('database.connections.mariadb.host'));

        return new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
    }

    private function start(array $payload): array
    {
        $directory = sys_get_temp_dir().'/e6-core-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->directories[] = $directory;
        $process = new Process([PHP_BINARY, base_path('tests/Support/CompetitionHistoryWorker.php'), json_encode([...$payload, 'directory' => $directory], JSON_THROW_ON_ERROR)], base_path());
        $process->setTimeout(25);
        $process->start();
        $this->workers[] = $process;
        $this->until(fn () => is_file($directory.'/connection'), 'worker connection id');

        return [$process, $directory, (int) json_decode(file_get_contents($directory.'/connection'))];
    }

    private function until(callable $condition, string $description): void
    {
        $deadline = microtime(true) + 12;
        do {
            if ($condition()) {
                return;
            }
            usleep(150000); // allow I_S cache refresh; success still requires the observed wait
        } while (microtime(true) < $deadline);
        $this->fail('Timeout: '.$description);
    }

    private function waiting(PDO $monitor, int $requester, int $blocker): void
    {
        $this->assertNotSame($requester, $blocker);
        try {
            $this->until(function () use ($monitor, $requester, $blocker) {
                foreach ($this->directories as $dir) {
                    if (is_file($dir.'/connection') && (int) json_decode(file_get_contents($dir.'/connection')) === $requester && is_file($dir.'/outcome')) {
                        $this->fail('Worker completed before lock wait: '.file_get_contents($dir.'/outcome'));
                    }
                }
                $q = $monitor->prepare('SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
                $q->execute([$requester, $blocker]);

                return (int) $q->fetchColumn() > 0;
            }, "InnoDB wait $requester -> $blocker");
        } catch (\Throwable $e) {
            foreach ([
                'SELECT trx_id,trx_mysql_thread_id,trx_state,trx_query FROM information_schema.INNODB_TRX',
                'SELECT * FROM information_schema.INNODB_LOCK_WAITS',
                'SELECT ID,STATE,INFO FROM information_schema.PROCESSLIST WHERE ID IN ('.(int) $requester.','.(int) $blocker.')',
            ] as $sql) {
                fwrite(STDERR, "\nE6 wait diagnostic: ".json_encode($monitor->query($sql)->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR)."\n");
            }
            throw $e;
        }
        fwrite(STDERR, "\nE6 verified wait: requester=$requester blocker=$blocker\n");
        $this->addToAssertionCount(1);
    }

    private function outcome(Process $worker, string $directory): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

        return json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
    }

    #[DataProvider('foreignKeys')]
    public function test_specific_parent_x_prevents_a_new_fk_reference(string $edge): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        $table = $column = '';
        $target = $parentId = $sourceId = 0;
        $parent = '';
        switch ($edge) {
            case 'category':
                [$table, $column, $sourceId, $target, $parent, $parentId] = ['categories', 'championship_id', $foreign->round->category_id, $own->round->category->championship_id, 'championships', $own->round->category->championship_id];
                break;
            case 'championship':
                [$table, $column, $sourceId, $target, $parent, $parentId] = ['championships', 'season_id', $foreign->round->category->championship_id, $own->round->category->championship->season_id, 'seasons', $own->round->category->championship->season_id];
                break;
            case 'round':
                [$table, $column, $sourceId, $target, $parent, $parentId] = ['rounds', 'category_id', $foreign->round_id, $own->round->category_id, 'categories', $own->round->category_id];
                break;
            case 'fixture':
                [$table, $column, $sourceId, $target, $parent, $parentId] = ['game_matches', 'round_id', $foreign->id, $own->round_id, 'rounds', $own->round_id];
                break;
            case 'side':
                [$table, $column, $sourceId, $target, $parent, $parentId] = ['game_matches', 'home_entry_id', $foreign->id, $own->home_entry_id, 'category_entries', $own->home_entry_id];
                break;
            case 'report':
                $sourceId = DB::table('match_result_reports')->insertGetId(['game_match_id' => $foreign->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id, 'side' => 'home', 'home_score' => 10, 'away_score' => 0, 'status' => 'submitted']);
                [$table,$column,$target,$parent,$parentId] = ['match_result_reports', 'game_match_id', $own->id, 'game_matches', $own->id];
                break;
            case 'request':
                $sourceId = DB::table('match_reschedule_requests')->insertGetId(['game_match_id' => $foreign->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id, 'side' => 'home', 'requested_scheduled_date' => '2027-07-03 17:00:00', 'requested_venue_id' => Venue::factory()->create()->id, 'status' => 'submitted']);
                [$table,$column,$target,$parent,$parentId] = ['match_reschedule_requests', 'game_match_id', $own->id, 'game_matches', $own->id];
                break;
            case 'withdrawal':
                [$sourceId] = $this->withdrawalEvidence($foreign);
                [$table,$column,$target,$parent,$parentId] = ['category_entry_withdrawals', 'category_entry_id', $own->home_entry_id, 'category_entries', $own->home_entry_id];
                break;
            case 'cause':
                [$target] = $this->withdrawalEvidence($own);
                [, $sourceId] = $this->withdrawalEvidence($foreign);
                [$table,$column,$parent,$parentId] = ['category_entry_withdrawal_matches', 'withdrawal_id', 'category_entry_withdrawals', $target];
                break;
        }
        $monitor = $this->monitor();
        $worker = $directory = null;
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($parent, $parentId, $table, $column, $sourceId, $target, $monitor, &$worker, &$directory): void {
            $tx->connection->table($parent)->where('id', $parentId)->lockForUpdate()->first();
            [$worker,$directory,$requester] = $this->start(['action' => 'sql', 'sql' => "UPDATE `$table` SET `$column` = ? WHERE id = ?", 'bindings' => [$target, $sourceId]]);
            $this->waiting($monitor, $requester, $tx->connectionId);
            $this->assertFalse(is_file($directory.'/outcome'));
        });
        $this->assertSame('ok', $this->outcome($worker, $directory)['status']);
        $this->assertSame($target, (int) DB::table($table)->where('id', $sourceId)->value($column));
    }

    public static function foreignKeys(): array
    {
        return array_map(fn ($s) => [$s], ['category', 'championship', 'round', 'fixture', 'side', 'report', 'request', 'withdrawal', 'cause']);
    }

    #[DataProvider('protectedParents')]
    public function test_provenance_and_revision_fk_parents_also_serialize(string $kind): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        $ownGenesis = $this->genesis($own->round->category);
        $foreignGenesis = $this->genesis($foreign->round->category);
        if (str_starts_with($kind, 'manifest')) {
            $row = $this->manifest($foreignGenesis);
            $sql = 'UPDATE league_generation_manifests SET category_id=?, genesis_id=?, genesis_digest=? WHERE id=?';
            $bindings = [$own->round->category_id, $ownGenesis['id'], $ownGenesis['genesis_digest'], $row['id']];
            [$parent,$id] = $kind === 'manifest-category' ? ['categories', $own->round->category_id] : ['league_category_geneses', $ownGenesis['id']];
        } elseif (str_starts_with($kind, 'revision')) {
            $row = $this->insertRevision($foreign);
            $sql = 'UPDATE game_match_result_revisions SET category_id=?, game_match_id=? WHERE id=?';
            $bindings = [$own->round->category_id, $own->id, $row['id']];
            [$parent,$id] = $kind === 'revision-category' ? ['categories', $own->round->category_id] : ['game_matches', $own->id];
        } else {
            [$withdrawal] = $this->withdrawalEvidence($own);
            $row = $this->observation($foreignGenesis);
            if ($kind === 'observation-withdrawal') {
                $sql = 'UPDATE category_entry_withdrawal_observations SET withdrawal_id=? WHERE id=?';
                $bindings = [$withdrawal, $row['id']];
                [$parent,$id] = ['category_entry_withdrawals', $withdrawal];
            } else {
                $sql = 'UPDATE category_entry_withdrawal_observations SET category_id=?, genesis_id=?, genesis_digest=? WHERE id=?';
                $bindings = [$own->round->category_id, $ownGenesis['id'], $ownGenesis['genesis_digest'], $row['id']];
                [$parent,$id] = ['categories', $own->round->category_id];
            }
        }
        $monitor = $this->monitor();
        $worker = $directory = null;
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($parent, $id, $sql, $bindings, $monitor, &$worker, &$directory): void {
            $query = $tx->connection->table($parent)->where('id', $id);
            if ($parent === 'league_category_geneses') {
                $query->forceIndex('uq_lcg_identity_digest');
            }
            $query->lockForUpdate()->first();
            [$worker,$directory,$requester] = $this->start(['action' => 'sql', 'sql' => $sql, 'bindings' => $bindings]);
            $this->waiting($monitor, $requester, $tx->connectionId);
            $this->assertFalse(is_file($directory.'/outcome'));
        });
        $this->assertSame('ok', $this->outcome($worker, $directory)['status']);
    }

    public static function protectedParents(): array
    {
        return array_map(fn ($s) => [$s], ['manifest-category', 'manifest-genesis', 'revision-category', 'revision-match', 'observation-category', 'observation-withdrawal']);
    }

    #[DataProvider('paymentOrders')]
    public function test_existing_payment_updates_require_request_locks_in_both_orders(bool $writerFirst): void
    {
        $category = Category::factory()->create();
        $request = DB::table('championship_registration_requests')->insertGetId([
            'championship_id' => $category->championship_id, 'user_id' => User::factory()->create()->id,
            'player_id' => Player::factory()->create()->id, 'payment_status' => 'pending',
        ]);
        $monitor = $this->monitor();
        if ($writerFirst) {
            DB::beginTransaction();
            DB::table('championship_registration_requests')->where('id', $request)->update(['payment_status' => 'legacy_unknown']);
            $blocker = (int) DB::selectOne('SELECT CONNECTION_ID() id')->id;
            [$worker,$directory,$requester] = $this->start(['action' => 'evaluate', 'kind' => 'championship', 'category' => $category->championship_id]);
            try {
                $this->waiting($monitor, $requester, $blocker);
                DB::commit();
            } finally {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            }
            $this->assertSame('DEFER_PRODUCT', $this->outcome($worker, $directory)['result']);
        } else {
            $worker = $directory = null;
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($category, $request, $monitor, &$worker, &$directory): void {
                $evidence = app(CompetitiveHistoryEvidenceReader::class)->read($tx, Scope::championship($category->championship_id));
                $this->assertSame([], $evidence->unresolved);
                [$worker,$directory,$requester] = $this->start(['action' => 'sql', 'sql' => 'UPDATE championship_registration_requests SET payment_status=? WHERE id=?', 'bindings' => ['PAID', $request]]);
                $this->waiting($monitor, $requester, $tx->connectionId);
            });
            $this->assertSame('ok', $this->outcome($worker, $directory)['status']);
        }
    }

    public static function paymentOrders(): array
    {
        return [[false], [true]];
    }

    public function test_requested_category_deleted_during_wait_is_typed_not_found(): void
    {
        $category = Category::factory()->create();
        $monitor = $this->monitor();
        DB::beginTransaction();
        DB::table('categories')->where('id', $category->id)->lockForUpdate()->first();
        $blocker = (int) DB::selectOne('SELECT CONNECTION_ID() id')->id;
        [$worker,$directory,$requester] = $this->start(['action' => 'evaluate', 'category' => $category->id]);
        try {
            $this->waiting($monitor, $requester, $blocker);
            // Synthetic empty fixture only: no deletion endpoint or guard integration.
            DB::table('categories')->where('id', $category->id)->delete();
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $this->assertSame(ModelNotFoundException::class, $this->outcome($worker, $directory)['class']);
    }

    public function test_external_entry_is_rejected_without_waiting_for_its_lock(): void
    {
        $own = $this->revisionMatch();
        $foreign = $this->revisionMatch();
        $own->update(['home_entry_id' => $foreign->home_entry_id]);
        $blocker = DB::build(config('database.connections.mariadb'));
        $blocker->beginTransaction();
        $blocker->table('category_entries')->where('id', $foreign->home_entry_id)->lockForUpdate()->first();
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn ($tx) => app(CompetitiveHistoryEvidenceReader::class)->read($tx, Scope::category($own->round->category_id)));
            $this->fail('Expected scope inconsistency');
        } catch (CompetitionScopeIntegrityException) {
            $this->addToAssertionCount(1);
        } finally {
            $blocker->rollBack();
            $blocker->disconnect();
        }
    }

    #[DataProvider('insertions')]
    public function test_new_children_cannot_be_inserted_behind_their_locked_parent(string $kind): void
    {
        $own = $this->revisionMatch();
        [$parent,$id] = ['game_matches', $own->id];
        if ($kind === 'report') {
            $table = 'match_result_reports';
            $row = ['game_match_id' => $own->id, 'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id, 'side' => 'home', 'home_score' => 10, 'away_score' => 0, 'status' => 'submitted'];
        } elseif ($kind === 'revision') {
            $table = 'game_match_result_revisions';
            $row = $this->revisionRow($own);
        } elseif ($kind === 'round') {
            $table = 'rounds';
            $row = Round::factory()->raw(['category_id' => $own->round->category_id]);
            [$parent,$id] = ['categories', $own->round->category_id];
        } else {
            $table = 'category_entry_withdrawals';
            $row = ['category_entry_id' => $own->home_entry_id, 'actor_user_id' => User::factory()->create()->id, 'reason' => 'Synthetic', 'confirmed_digest' => hash('sha256', 'fixture'), 'withdrawn_at' => '2026-11-21 10:00:00'];
            [$parent,$id] = ['category_entries', $own->home_entry_id];
        }
        $sql = 'INSERT INTO `'.$table.'` (`'.implode('`,`', array_keys($row)).'`) VALUES ('.implode(',', array_fill(0, count($row), '?')).')';
        $monitor = $this->monitor();
        $worker = $directory = null;
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($parent, $id, $sql, $row, $monitor, &$worker, &$directory): void {
            $tx->connection->table($parent)->where('id', $id)->lockForUpdate()->first();
            [$worker,$directory,$requester] = $this->start(['action' => 'sql', 'sql' => $sql, 'bindings' => array_values($row)]);
            $this->waiting($monitor, $requester, $tx->connectionId);
            $this->assertFalse(is_file($directory.'/outcome'));
        });
        $this->assertSame('ok', $this->outcome($worker, $directory)['status']);
    }

    public static function insertions(): array
    {
        return [['report'], ['revision'], ['round'], ['withdrawal']];
    }

    public function test_report_committed_while_evaluator_waits_is_observed_under_the_category_mutex(): void
    {
        $f = $this->writerFixture();
        $monitor = $this->monitor();
        DB::beginTransaction();
        DB::table('categories')->where('id', $f['category']->id)->lockForUpdate()->first();
        $id = (int) DB::selectOne('SELECT CONNECTION_ID() id')->id;
        [$worker,$directory,$requester] = $this->start(['action' => 'evaluate', 'category' => $f['category']->id]);
        try {
            $this->waiting($monitor, $requester, $id);
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0);
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $this->assertSame(['status' => 'ok', 'result' => 'DENY_PROTECTED'], $this->outcome($worker, $directory));
    }

    public function test_real_instrumented_withdrawal_is_seen_without_rewriting_its_causal_history(): void
    {
        $f = $this->writerFixture();
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->provenanceSnapshot();
        $evidence = app(CompetitionDestructiveTransaction::class)->run(fn ($tx) => app(CompetitiveHistoryEvidenceReader::class)->read($tx, Scope::category($f['category']->id)));
        $this->assertSame(1, $evidence->protected['withdrawal_causes']);
        $this->assertSame(1, $evidence->protected['result_revisions']);
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public function test_real_lock_timeout_rolls_back_earlier_synthetic_writes(): void
    {
        $a = User::factory()->create(['name' => 'Before A']);
        $b = User::factory()->create(['name' => 'Before B']);
        $blocker = DB::build(config('database.connections.mariadb'));
        $blocker->beginTransaction();
        $blocker->table('users')->where('id', $b->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout=1');
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($a, $b): void {
                $tx->connection->table('users')->where('id', $a->id)->update(['name' => 'Partial']);
                $tx->connection->table('users')->where('id', $b->id)->update(['name' => 'Never']);
            });
            $this->fail('Expected real 1205');
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame(1205, $e->databaseError);
            $this->assertSame('rolled_back', $e->outcome);
        } finally {
            $blocker->rollBack();
            $blocker->disconnect();
            DB::statement('SET SESSION innodb_lock_wait_timeout=50');
        }
        $this->assertSame('Before A', $a->fresh()->name);
        $this->assertSame('Before B', $b->fresh()->name);
    }

    public function test_real_innodb_deadlock_has_a_full_unit_victim_and_no_replay(): void
    {
        $a = User::factory()->create(['name' => 'Before A']);
        $b = User::factory()->create(['name' => 'Before B']);
        $monitor = $this->monitor();
        $parentOutcome = 'ok';
        $worker = $directory = null;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($a, $b, $monitor, &$worker, &$directory): void {
                $tx->connection->table('users')->where('id', $a->id)->update(['name' => 'Parent partial']);
                [$worker,$directory,$requester] = $this->start(['action' => 'deadlock', 'first' => $b->id, 'sql' => 'UPDATE users SET name = ? WHERE id = ?', 'bindings' => ['Worker final', $a->id]]);
                $this->until(fn () => is_file($directory.'/holding'), 'worker first lock');
                $this->waiting($monitor, $requester, $tx->connectionId);
                $tx->connection->table('users')->where('id', $b->id)->update(['name' => 'Parent final']);
            });
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame(1213, $e->databaseError);
            $this->assertSame('rolled_back', $e->outcome);
            $parentOutcome = 'victim';
        }
        $result = $this->outcome($worker, $directory);
        if ($parentOutcome === 'victim') {
            $this->assertSame('ok', $result['status']);
            $this->assertSame('Worker final', $a->fresh()->name);
            $this->assertSame('Worker partial', $b->fresh()->name);
        } else {
            $this->assertSame(1213, $result['errno']);
            $this->assertSame('rolled_back', $result['outcome']);
            $this->assertSame('Parent partial', $a->fresh()->name);
            $this->assertSame('Parent final', $b->fresh()->name);
        }
    }
}
