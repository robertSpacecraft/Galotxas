<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PDO;
use Pdo\Mysql;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

/** Since PHP 8.4 Laravel opens connections with PDO::connect(), which returns a PDO subclass. */
class CompetitionPdoDriverTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_the_unit_pins_the_driver_specific_pdo_under_read_committed(): void
    {
        $user = User::factory()->create();
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $default = $pdo->query('SELECT @@tx_isolation')->fetchColumn();
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $this->assertSame(Mysql::class, $pdo::class);
        $this->assertSame('REPEATABLE-READ', $default);

        $committed = 0;
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $pdo, $id, $observer, &$committed): void {
            $this->assertSame($pdo, $tx->connection->getPdo());
            $this->assertSame($pdo, $tx->connection->getReadPdo());
            $this->assertSame($id, $tx->connectionId);
            $this->assertSame($id, (int) $tx->connection->selectOne('SELECT CONNECTION_ID() id')->id);
            $this->assertTrue($pdo->inTransaction());
            $this->assertNotNull($tx->connection->table('users')->where('id', $user->id)->lockForUpdate()->first());

            // The server's own view of the open transaction, not the session default.
            $statement = $observer->prepare('SELECT trx_isolation_level FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id = ?');
            $statement->execute([$id]);
            $this->assertSame(['READ COMMITTED'], $statement->fetchAll(PDO::FETCH_COLUMN));

            DB::afterCommit(function () use (&$committed): void {
                $committed++;
            });
        });

        $this->assertSame(1, $committed);
        $this->assertSame($connection, DB::connection());
        $this->assertSame($pdo, $connection->getPdo());
        $this->assertSame($id, (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
        $this->assertSame($default, $pdo->query('SELECT @@tx_isolation')->fetchColumn());
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, $connection->transactionLevel());
        $this->assertTrue(app('db.transactions')->getPendingTransactions()->isEmpty());
        $this->assertTrue(app('db.transactions')->getCommittedTransactions()->isEmpty());
    }
}
