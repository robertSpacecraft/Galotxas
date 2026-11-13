<?php

namespace App\Services\LeagueCompetition;

enum FixtureOutcome: string
{
    case GenuineEligible = 'genuine_eligible';
    case GenuineWithdrawn = 'genuine_withdrawn';
    case NotPlayed = 'not_played';
    case LegacyAnnulled = 'legacy_annulled';
    case Pending = 'pending';
    case Ambiguous = 'ambiguous';
    case Inconsistent = 'inconsistent';
}
