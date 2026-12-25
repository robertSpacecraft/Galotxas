<?php

namespace App\Services;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\LeagueCompetition\PersistLeagueOfficialResultV2;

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
            if (OfficialResultConflict::recoverable($error)) {
                throw new OfficialResultConcurrencyConflictException($error);
            }

            throw $error;
        }
    }
}
