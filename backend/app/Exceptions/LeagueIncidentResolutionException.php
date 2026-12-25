<?php

namespace App\Exceptions;

use DomainException;

/** Controlled rejection of an administrative League incident resolution. */
final class LeagueIncidentResolutionException extends DomainException {}
