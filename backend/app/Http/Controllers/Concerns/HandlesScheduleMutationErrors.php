<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\ScheduleGenerationException;
use App\Models\Category;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;
use PDOException;
use Throwable;

trait HandlesScheduleMutationErrors
{
    public const SCHEDULE_FAILURE_MESSAGE = 'No se pudo confirmar el cambio de calendario. Recarga la página y, si persiste el problema, solicita una revisión técnica.';

    protected function scheduleMutationError(Throwable $exception): RedirectResponse
    {
        if ($exception instanceof ModelNotFoundException && $exception->getModel() === Category::class) {
            throw $exception;
        }
        // A database error, including one wrapped by a domain exception, is not
        // classified as an E6 rejection from an errno alone. Keep details server-side.
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof PDOException) {
                report($exception);

                return back()->with('error', self::SCHEDULE_FAILURE_MESSAGE);
            }
        }
        if ($exception instanceof ScheduleGenerationException || $exception instanceof DomainException || $exception instanceof InvalidArgumentException) {
            return back()->with('error', $exception->getMessage());
        }
        report($exception);

        return back()->with('error', self::SCHEDULE_FAILURE_MESSAGE);
    }
}
