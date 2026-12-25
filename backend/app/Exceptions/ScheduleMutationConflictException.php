<?php

namespace App\Exceptions;

use App\Models\Category;
use App\Models\Championship;
use InvalidArgumentException;
use RuntimeException;

/** Closed domain vocabulary. Does not authorize mutation or choose guard precedence. */
final class ScheduleMutationConflictException extends RuntimeException
{
    public const PROTECTED_CALENDAR = 'No se puede sustituir este calendario porque alguno de sus partidos conserva historia protegida';

    public const PROTECTED_CUP = 'No se puede eliminar la Copa porque alguno de sus partidos conserva historia protegida';

    public const LEAGUE_PROVENANCE = 'No se puede generar o regenerar la Liga: la procedencia existente requiere un workflow de generación compatible que todavía no está disponible';

    private function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $missingModel = null,
        public readonly ?int $missingId = null,
    ) {
        parent::__construct($message);
    }

    public static function protectedCalendar(): self
    {
        return new self('protected_calendar', self::PROTECTED_CALENDAR);
    }

    public static function protectedCup(): self
    {
        return new self('protected_cup', self::PROTECTED_CUP);
    }

    public static function leagueProvenance(): self
    {
        return new self('league_provenance', self::LEAGUE_PROVENANCE);
    }

    /** Only at an exact required-root lookup, after confirming absence under E6. */
    public static function missingRoot(string $model, int $id): self
    {
        if (! in_array($model, [Championship::class, Category::class], true) || $id < 1) {
            throw new InvalidArgumentException('La ausencia debe identificar una raíz de calendario.');
        }

        return new self('missing_root', 'La raíz de calendario ya no existe.', $model, $id);
    }
}
