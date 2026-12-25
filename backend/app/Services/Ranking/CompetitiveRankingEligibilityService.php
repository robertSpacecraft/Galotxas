<?php

namespace App\Services\Ranking;

use App\Services\CategoryEntryService;
use Illuminate\Database\Eloquent\Builder;

class CompetitiveRankingEligibilityService
{
    /** Pure counterpart for a caller-owned coherent snapshot. */
    public function isNotWithdrawn(string $status, bool $hasWithdrawal): bool
    {
        return $status !== CategoryEntryService::WITHDRAWN && ! $hasWithdrawal;
    }

    /** Withdrawal exclusion only; callers retain their other entry status rules. */
    public function excludeWithdrawnEntries(Builder $query): Builder
    {
        return $query
            ->where('status', '!=', CategoryEntryService::WITHDRAWN)
            ->whereDoesntHave('withdrawal');
    }
}
