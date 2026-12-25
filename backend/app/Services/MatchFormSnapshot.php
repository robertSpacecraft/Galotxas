<?php

namespace App\Services;

use App\Models\GameMatch;

/** All presentation relations are materialized inside the same read snapshot. */
final readonly class MatchFormSnapshot
{
    public function __construct(public GameMatch $match, public string $writePrecondition) {}
}
