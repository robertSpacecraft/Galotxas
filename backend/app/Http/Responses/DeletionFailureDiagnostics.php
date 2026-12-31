<?php

namespace App\Http\Responses;

use App\Exceptions\CompetitionCleanupFailureException;
use SplObjectStorage;
use Throwable;

/** Bounded exception graph serialization shared by the two local deletion adapters. */
final class DeletionFailureDiagnostics
{
    public static function value(mixed $value, SplObjectStorage $seen): mixed
    {
        if ($value instanceof Throwable) {
            if ($seen->offsetExists($value)) {
                return ['exception_ref' => $seen[$value]];
            }
            $seen[$value] = count($seen) + 1;
            $diagnostic = ['exception_id' => $seen[$value], 'type' => $value::class,
                'message' => $value->getMessage(), 'trace' => $value->getTraceAsString(),
                'previous' => self::value($value->getPrevious(), $seen)];
            if ($value instanceof CompetitionCleanupFailureException) {
                $diagnostic['failures'] = self::value($value->failures, $seen);
            }

            return $diagnostic;
        }
        if (is_array($value)) {
            return array_map(fn ($item) => self::value($item, $seen), $value);
        }

        return $value;
    }
}
