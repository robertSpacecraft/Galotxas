<?php

namespace Tests\Support;

use App\Support\Migrations\GameMatchResultRevisionMigration;
use Closure;

class ResultRevisionFaultRunner extends GameMatchResultRevisionMigration
{
    public ?Closure $fault = null;

    public ?Closure $createFault = null;

    public int $createCalls = 0;

    protected function checkpoint(string $state, ?string $table): void
    {
        if ($this->fault) {
            ($this->fault)($state, $table);
        }
    }

    protected function executeCreate(string $sql): void
    {
        $this->createCalls++;
        if ($this->createFault) {
            ($this->createFault)($sql, $this->pdo);

            return;
        }
        parent::executeCreate($sql);
    }
}
