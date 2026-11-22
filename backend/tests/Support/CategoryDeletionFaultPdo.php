<?php

namespace Tests\Support;

use Closure;
use PDO;
use PDOStatement;

/** Controlled faults around REAL disposable MariaDB statements, never app hooks. */
class CategoryDeletionFaultPdo extends PDO
{
    public ?Closure $afterDelete = null;

    public ?Closure $beforeCommit = null;

    public ?Closure $afterCommit = null;

    public ?Closure $beforeRollback = null;

    public int $deletes = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public function __construct()
    {
        parent::__construct('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [CategoryDeletionFaultStatement::class, [$this]],
        ]);
    }

    public function commit(): bool
    {
        $this->commits++;
        ($this->beforeCommit)?->__invoke($this);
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

class CategoryDeletionFaultStatement extends PDOStatement
{
    protected function __construct(private readonly CategoryDeletionFaultPdo $owner) {}

    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if (preg_match('/^delete from `categories` /i', $this->queryString)) {
            $this->owner->deletes++;
            ($this->owner->afterDelete)?->__invoke($this->owner);
        }

        return $result;
    }
}
