<?php

namespace Tests\Support;

use App\Models\GameMatch;
use App\Services\MatchWritePrecondition;
use Illuminate\Support\Facades\DB;

/** Test caller obtains a real server token; no production contract is bypassed. */
final class AdministrativeMatchPrecondition
{
    public static function for(GameMatch $match): string
    {
        if (DB::transactionLevel() > 0) {
            return app(MatchWritePrecondition::class)->token($match->fresh(['round.category.championship']), false);
        }

        return app(MatchWritePrecondition::class)->form($match->id)->writePrecondition;
    }
}
