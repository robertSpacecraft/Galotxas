<?php

namespace Tests\Support;

use Closure;
use PDO;
use PDOException;
use PDOStatement;

/** Test-only pauses surround actual PDO operations; no application event listeners. */
class AncestorConcurrencyPdo extends PDO
{
    public ?Closure $afterStatement = null;

    public ?Closure $beforeStatement = null;

    public ?Closure $afterCommit = null;

    public array $sql = [];

    public array $snapshots = [];

    public array $events = [];

    public int $begins = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public function __construct()
    {
        parent::__construct('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [AncestorConcurrencyStatement::class, [$this]],
        ]);
    }

    public static function identity(PDO $pdo): array
    {
        return $pdo->query('SELECT CONNECTION_ID() AS connection, DATABASE() AS db, CURRENT_USER() AS account,
            @@hostname AS server, @@port AS port, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
    }

    public static function lockWaits(PDO $observer, int $requester, int $blocker): array
    {
        $query = $observer->prepare('SELECT r.trx_mysql_thread_id requester, b.trx_mysql_thread_id blocker,
            r.trx_id requesting_trx, b.trx_id blocking_trx, r.trx_isolation_level requester_isolation,
            b.trx_isolation_level blocker_isolation, r.trx_query, rl.lock_table, rl.lock_index, rl.lock_type,
            rl.lock_mode, rl.lock_data, bl.lock_table blocking_table, bl.lock_index blocking_index,
            bl.lock_mode blocking_mode, bl.lock_data blocking_data
            FROM information_schema.INNODB_LOCK_WAITS w
            JOIN information_schema.INNODB_TRX r ON r.trx_id = w.requesting_trx_id
            JOIN information_schema.INNODB_TRX b ON b.trx_id = w.blocking_trx_id
            JOIN information_schema.INNODB_LOCKS rl ON rl.lock_id = w.requested_lock_id
            JOIN information_schema.INNODB_LOCKS bl ON bl.lock_id = w.blocking_lock_id
            WHERE r.trx_mysql_thread_id = ? AND b.trx_mysql_thread_id = ?');
        $query->execute([$requester, $blocker]);

        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function beginTransaction(): bool
    {
        $this->begins++;
        $result = parent::beginTransaction();
        $this->events[] = ['event' => 'begin', 'physical' => $this->inTransaction(), 'sql_offset' => count($this->sql)];

        return $result;
    }

    public function exec(string $statement): int|false
    {
        $this->sql[] = ['sql' => $statement, 'params' => [], 'via' => 'exec'];

        return parent::exec($statement);
    }

    public function commit(): bool
    {
        $snapshot = AncestorRaceState::snapshot($this);
        $sent = hrtime(true);
        $result = parent::commit();
        $this->commits++;
        $this->snapshots[] = $snapshot;
        $this->events[] = ['event' => 'commit_ack', 'physical' => $this->inTransaction(), 'sent_ns' => $sent, 'ack_ns' => hrtime(true)];
        ($this->afterCommit)?->__invoke($this);

        return $result;
    }

    public function rollBack(): bool
    {
        $sent = hrtime(true);
        $this->rollbacks++;
        $result = parent::rollBack();
        $this->events[] = ['event' => 'rollback_ack', 'physical' => $this->inTransaction(), 'sent_ns' => $sent, 'ack_ns' => hrtime(true)];

        return $result;
    }
}

class AncestorConcurrencyStatement extends PDOStatement
{
    private array $bindings = [];

    protected function __construct(private readonly AncestorConcurrencyPdo $owner) {}

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bindings[$param] = $value;

        return parent::bindValue($param, $value, $type);
    }

    public function execute(?array $params = null): bool
    {
        $index = count($this->owner->sql);
        $this->owner->sql[] = ['sql' => $this->queryString, 'params' => $params ?? $this->bindings];
        ($this->owner->beforeStatement)?->__invoke($this->queryString, $params, $this->owner);
        $this->owner->sql[$index]['sent_ns'] = hrtime(true);
        try {
            $result = parent::execute($params);
        } catch (PDOException $error) {
            $this->owner->sql[$index]['error'] = ['errno' => $error->errorInfo[1] ?? null,
                'physical_on_statement_error' => $this->owner->inTransaction()];
            throw $error;
        }
        $this->owner->sql[$index]['ack_ns'] = hrtime(true);
        // Physical PDO row count, so destructive batches are verified per statement.
        $this->owner->sql[$index]['affected'] = $this->rowCount();
        ($this->owner->afterStatement)?->__invoke($this->queryString, $params, $this->owner);

        return $result;
    }
}
