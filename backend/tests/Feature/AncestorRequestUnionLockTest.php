<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAncestorDeletionFixtures;
use Tests\Support\AncestorDeletionFaultPdo;
use Tests\Support\MonotonicDeadline;
use Tests\TestCase;

/** Bounded reader-lock proof only; not C1.2-C destructive race qualification. */
class AncestorRequestUnionLockTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAncestorDeletionFixtures;
    use DatabaseTruncation;

    public function test_physical_primary_traversal_waits_on_low_external_suggestion_before_high_owned_request(): void
    {
        $own = Category::factory()->create();
        $foreign = Category::factory()->create();
        $low = $this->registrationRequest($foreign->championship_id, 'paid', $own->id);
        $high = $this->registrationRequest($own->championship_id);
        $this->assertLessThan($high, $low);
        $monitor = $this->ancestorObserver(true);
        $probe = $this->ancestorObserver();
        $directory = sys_get_temp_dir().'/e6-union-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $worker = new Process([PHP_BINARY, base_path('tests/Support/CompetitionHistoryWorker.php'), json_encode([
            'action' => 'evaluate', 'kind' => 'championship', 'category' => $own->championship_id, 'directory' => $directory,
        ], JSON_THROW_ON_ERROR)], base_path());
        $worker->setTimeout(20);
        DB::beginTransaction();
        DB::table('championship_registration_requests')->where('id', $low)->lockForUpdate()->first();
        $blocker = (int) DB::selectOne('SELECT CONNECTION_ID() id')->id;
        try {
            $worker->start();
            $this->until(fn () => is_file($directory.'/connection'), 'reader connection');
            $requester = (int) json_decode(file_get_contents($directory.'/connection'));
            $wait = null;
            $this->until(function () use ($monitor, $requester, $blocker, &$wait): bool {
                $query = $monitor->prepare('SELECT r.trx_query, l.lock_index, l.lock_data FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id JOIN information_schema.INNODB_LOCKS l ON l.lock_id=w.requested_lock_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
                $query->execute([$requester, $blocker]);
                $wait = $query->fetch(PDO::FETCH_ASSOC);

                return $wait !== false;
            }, 'physical request union wait');
            $this->assertSame('PRIMARY', $wait['lock_index']);
            $this->assertSame((string) $low, $wait['lock_data']);
            $this->assertStringContainsString('force index (PRIMARY)', $wait['trx_query']);
            $this->assertStringContainsString('order by `id` asc for update', $wait['trx_query']);
            $plan = $monitor->query('EXPLAIN '.$wait['trx_query'])->fetchAll(PDO::FETCH_ASSOC);
            $this->assertSame('PRIMARY', $plan[0]['key']);
            $this->assertStringNotContainsString('filesort', strtolower($plan[0]['Extra'] ?? ''));
            // Crucial physical assertion: while the production reader waits for
            // LOW, HIGH remains free. The old two batches would hold HIGH first.
            $probe->beginTransaction();
            $this->assertSame($high, (int) $probe->query('SELECT id FROM championship_registration_requests WHERE id='.$high.' FOR UPDATE NOWAIT')->fetchColumn());
            $probe->rollBack();
            fwrite(STDERR, "\nC1.2-B bounded union proof: ".json_encode(['server' => $monitor->query('SELECT VERSION()')->fetchColumn(),
                'blocker' => $blocker, 'reader' => $requester, 'wait' => $wait, 'higher_pk_free' => $high, 'explain' => $plan], JSON_THROW_ON_ERROR)."\n");
            DB::rollBack();
            $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
            $outcome = json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['status' => 'ok', 'result' => 'ALLOW_CORE'], $outcome);
            $this->assertDatabaseHas('championship_registration_requests', ['id' => $low, 'payment_status' => 'paid', 'suggested_category_id' => $own->id]);
        } finally {
            if ($probe->inTransaction()) {
                $probe->rollBack();
            }
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            if ($worker->isRunning()) {
                $worker->stop();
            }
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function test_locked_request_must_still_satisfy_the_union_predicate(): void
    {
        $own = Category::factory()->create();
        $foreign = Category::factory()->create();
        $id = $this->registrationRequest($own->championship_id);
        $pdo = new AncestorDeletionFaultPdo;
        $changed = false;
        $pdo->afterStatement = static function ($sql, $pinned) use (&$changed, $id, $foreign): void {
            if (! $changed && str_contains($sql, 'select `id` from `championship_registration_requests`') && ! str_contains($sql, 'for update')) {
                $changed = true;
                // Controlled impossible same-PDO change, not a production writer.
                $pinned->exec('UPDATE championship_registration_requests SET championship_id='.$foreign->championship_id.', suggested_category_id=NULL WHERE id='.$id);
            }
        };
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn ($tx) => app(CompetitiveHistoryEvidenceReader::class)
                ->read($tx, CompetitionDestructionScope::championship($own->championship_id)));
            $this->fail('Changed union membership must fail closed');
        } catch (CompetitionScopeIntegrityException $exception) {
            $this->assertSame('scope_inconsistent', $exception->reason);
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertInstanceOf(CompetitionScopeIntegrityException::class, $exception->getPrevious());
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertTrue($changed);
        $this->assertSame(0, $pdo->deletes);
        $this->assertDatabaseHas('championship_registration_requests', ['id' => $id, 'championship_id' => $own->championship_id]);
    }

    private function until(callable $condition, string $description): void
    {
        $deadline = MonotonicDeadline::start(10);
        do {
            if ($condition()) {
                return;
            }
            usleep(150000);
        } while ($deadline->isBefore());
        $this->fail('Bounded union proof timed out: '.$description);
    }
}
