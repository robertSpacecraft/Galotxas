<?php

namespace App\Services\LeagueCompetition;

use Illuminate\Database\Query\Builder;

final class LeagueSnapshotProjection
{
    public static function shape(string $group): array
    {
        return CompetitionSnapshot::SHAPES[$group];
    }

    /** Normalize only the declared columns, without coercing malformed SQL values. */
    public static function rows(Builder $query, array $shape, bool $lock): array
    {
        $shape = ['id' => 'int'] + $shape;

        return ($lock ? $query->lockForUpdate() : $query)->orderBy('id')->get(array_keys($shape))
            ->map(static fn (object $record): array => self::normalize((array) $record, $shape))->all();
    }

    public static function normalize(array $row, array $shape): array
    {
        foreach ($shape as $column => $type) {
            $value = $row[$column];
            if ($value === null && str_starts_with($type, '?')) {
                continue;
            }
            if (ltrim($type, '?') === 'int') {
                if (is_string($value) && (string) (int) $value === $value) {
                    $row[$column] = $value = (int) $value;
                }
                $valid = is_int($value);
            } else {
                $valid = is_string($value);
            }
            if (! $valid) {
                throw new InvalidCompetitionSnapshot('snapshot_invalid_column_type', ['column' => $column]);
            }
        }

        return $row;
    }
}
