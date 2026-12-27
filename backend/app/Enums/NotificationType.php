<?php

namespace App\Enums;

/** Stable names: stored in the database and published by the API. */
enum NotificationType: string
{
    case MATCH_RESULT_RECORDED = 'match.result_recorded';
    case MATCH_RESULT_DISPUTED = 'match.result_disputed';
    case MATCH_DISPUTE_RESOLVED = 'match.dispute_resolved';
}
