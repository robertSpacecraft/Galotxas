<?php

namespace App\Services;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\LeagueCompetition\PersistLeagueOfficialResultV2;
use Illuminate\Database\QueryException;

class OfficializeLeagueResultService
{
    public function __construct(private readonly PersistLeagueOfficialResultV2 $writer) {}

    /** Requires a root transaction on the default MariaDB connection. */
    public function officialize(Category|int $category, User $actor): CategoryOfficialResult
    {
        $id = $category instanceof Category ? (int) $category->getKey() : $category;

        try {
            return $this->writer->persist($id, $actor);
        } catch (CompetitionTransactionFailureException $error) {
            if ($error->outcome === 'rolled_back' && $error->databaseErrorSource === 'e6_connection'
                && $error->cleanupFailures === [] && $error->compensationFailures === [] && $error->rollbackFailure === null
                && (in_array($error->databaseError, [1213, 1205], true) || $this->isRootSlotCollision($error))) {
                throw new OfficialResultConcurrencyConflictException($error);
            }

            throw $error;
        }
    }

    private function isRootSlotCollision(CompetitionTransactionFailureException $error): bool
    {
        $query = $error->getPrevious();

        return $error->databaseError === 1062 && $query instanceof QueryException
            && str_starts_with($query->getSql(), 'insert into `category_official_results` ')
            && preg_match("/ for key '(?:category_official_results\\.)?category_official_results_(?:current|version)_unique'$/D",
                $query->errorInfo[2] ?? '') === 1;
    }
}
