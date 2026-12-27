<?php

namespace App\Enums;

/** Stable names: stored in the database and published by the API. */
enum NotificationType: string
{
    case MATCH_RESULT_RECORDED = 'match.result_recorded';
    case MATCH_RESULT_DISPUTED = 'match.result_disputed';
    case MATCH_DISPUTE_RESOLVED = 'match.dispute_resolved';
    case MATCH_POSTPONED = 'match.postponed';
    case MATCH_CANCELLED = 'match.cancelled';
    case REGISTRATION_APPROVED = 'registration.approved';
    case REGISTRATION_REJECTED = 'registration.rejected';
    case LEAGUE_ENTRY_WITHDRAWN = 'league.entry_withdrawn';
    case LEAGUE_CALENDAR_AVAILABLE = 'league.calendar_available';
    case CUP_PHASE_QUALIFIED = 'cup.phase_qualified';
}
