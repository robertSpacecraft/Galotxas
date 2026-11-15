<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/** Prevent committed fixtures leaking into the next RefreshDatabase class. */
trait CleansTruncatedDatabase
{
    protected function tearDownCleansTruncatedDatabase(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        $this->truncateTablesForAllConnections();
    }
}
