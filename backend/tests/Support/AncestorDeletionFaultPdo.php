<?php

namespace Tests\Support;

use Closure;
use PDO;
use PDOStatement;

/** Controlled PDO-boundary injection; production listeners and coordinator stay unchanged. */
class AncestorDeletionFaultPdo extends PDO
{
    public ?Closure $afterStatement = null;

    public ?Closure $beforeBegin = null;

    public ?Closure $afterBegin = null;

    public ?Closure $afterDelete = null;

    public ?Closure $beforeCommit = null;

    public ?Closure $afterCommit = null;

    public ?Closure $beforeRollback = null;

    public int $begins = 0;

    public int $deletes = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public array $sql = [];

    public function __construct()
    {
        parent::__construct('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [AncestorDeletionFaultStatement::class, [$this]],
        ]);
    }

    public function beginTransaction(): bool
    {
        $this->begins++;
        ($this->beforeBegin)?->__invoke($this);
        $result = parent::beginTransaction();
        ($this->afterBegin)?->__invoke($this);

        return $result;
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

class AncestorDeletionFaultStatement extends PDOStatement
{
    protected function __construct(private readonly AncestorDeletionFaultPdo $owner) {}

    public function execute(?array $params = null): bool
    {
        $this->owner->sql[] = ['sql' => $this->queryString, 'bindings' => $params];
        $result = parent::execute($params);
        if (preg_match('/^delete from `(championships|seasons)` /i', $this->queryString)) {
            $this->owner->deletes++;
            ($this->owner->afterDelete)?->__invoke($this->owner);
        }
        ($this->owner->afterStatement)?->__invoke($this->queryString, $this->owner);

        return $result;
    }
}
