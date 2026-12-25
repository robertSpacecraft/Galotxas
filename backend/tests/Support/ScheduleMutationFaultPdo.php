<?php

namespace Tests\Support;

use Closure;
use PDO;
use PDOException;
use PDOStatement;

/** Real isolated MariaDB with explicitly controlled faults; no app listeners. */
class ScheduleMutationFaultPdo extends PDO
{
    public ?Closure $afterDelete = null;

    public ?Closure $afterStatement = null;

    public ?Closure $afterCommit = null;

    public ?Closure $beforeRollback = null;

    public int $begins = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public array $statements = [];

    public array $errors = [];

    public function __construct()
    {
        parent::__construct('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [ScheduleMutationFaultStatement::class, [$this]],
        ]);
    }

    public function beginTransaction(): bool
    {
        $this->begins++;

        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        $this->commits++;
        $result = parent::commit();
        ($this->afterCommit)?->__invoke($this);

        return $result;
    }

    public function rollBack(): bool
    {
        $this->rollbacks++;
        ($this->beforeRollback)?->__invoke($this);

        return parent::rollBack();
    }
}

class ScheduleMutationFaultStatement extends PDOStatement
{
    protected function __construct(private readonly ScheduleMutationFaultPdo $owner) {}

    public function execute(?array $params = null): bool
    {
        try {
            $result = parent::execute($params);
        } catch (PDOException $exception) {
            $this->owner->errors[] = ['sql' => $this->queryString, 'errorInfo' => $exception->errorInfo,
                'in_transaction' => $this->owner->inTransaction()];
            throw $exception;
        }
        $this->owner->statements[] = ['sql' => $this->queryString, 'affected' => $this->rowCount()];
        ($this->owner->afterStatement)?->__invoke($this->queryString);
        if (preg_match('/^delete from /i', $this->queryString)) {
            ($this->owner->afterDelete)?->__invoke($this->owner);
        }

        return $result;
    }
}
