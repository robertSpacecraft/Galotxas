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
        $result = parent::commit();
        $this->commits++;
        $this->snapshots[] = $snapshot;
        $this->events[] = ['event' => 'commit_ack', 'physical' => $this->inTransaction()];
        ($this->afterCommit)?->__invoke($this);

        return $result;
    }

    public function rollBack(): bool
    {
        $this->rollbacks++;
        $result = parent::rollBack();
        $this->events[] = ['event' => 'rollback_ack', 'physical' => $this->inTransaction()];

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
        try {
            $result = parent::execute($params);
        } catch (PDOException $error) {
            $this->owner->sql[$index]['error'] = ['errno' => $error->errorInfo[1] ?? null,
                'physical_on_statement_error' => $this->owner->inTransaction()];
            throw $error;
        }
        ($this->owner->afterStatement)?->__invoke($this->queryString, $params, $this->owner);

        return $result;
    }
}
