<?php

namespace App\Services\CompetitionHistory;

enum CompetitiveHistoryOutcome: string
{
    case ALLOW_CORE = 'ALLOW_CORE';
    case DENY_PROTECTED = 'DENY_PROTECTED';
    case DEFER_PRODUCT = 'DEFER_PRODUCT';
}
