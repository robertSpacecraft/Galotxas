<?php

namespace App\Services;

use App\Exceptions\CompetitionTransactionFailureException;
use Illuminate\Database\QueryException;

/** Recoverable conflicts of an official-result root, shared by League and Cup v2. */
final class OfficialResultConflict
{
    /**
     * Only a confirmed rollback of the protected connection, without cleanup
     * failures, can turn 1213/1205 or a known root slot collision into a retry.
     */
    public static function recoverable(CompetitionTransactionFailureException $error): bool
    {
        return $error->outcome === 'rolled_back' && $error->databaseErrorSource === 'e6_connection'
            && $error->cleanupFailures === [] && $error->compensationFailures === [] && $error->rollbackFailure === null
            && (in_array($error->databaseError, [1213, 1205], true) || self::isRootSlotCollision($error));
    }

    private static function isRootSlotCollision(CompetitionTransactionFailureException $error): bool
    {
        $query = $error->getPrevious();

        return $error->databaseError === 1062 && $query instanceof QueryException
            && str_starts_with($query->getSql(), 'insert into `category_official_results` ')
            && preg_match("/ for key '(?:category_official_results\\.)?category_official_results_(?:current|version)_unique'$/D",
                $query->errorInfo[2] ?? '') === 1;
    }
}
