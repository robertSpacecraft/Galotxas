<?php

namespace App\Http\Responses;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Exceptions\VenueOccupancyConflictException;
use App\Models\Category;
use App\Models\Championship;
use App\Services\CompetitionWithdrawalGuard;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchScheduleTimePolicy;
use App\Services\VenueOccupancyService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Throwable;

/** Blade adapter for D07-D10 E6 roots. Accepts failures leaving E6, never success. */
final class ScheduleMutationResponse
{
    // Presentation allowlist of existing sports messages, not a new guard order.
    private const SPORTS_MESSAGES = [
        'El campeonato no tiene categorías para generar la liga.',
        'El campeonato no tiene categorías sin archivar para generar la liga.',
        'No se puede regenerar la liga: existe historial de resultados oficiales.',
        'No se puede regenerar la liga: existe Copa u otra estructura dependiente. Revisa el campeonato.',
        'No se puede regenerar la liga: hay resultados o cambios de estado con historia que debe conservarse.',
        'No se puede regenerar la liga: hay informes de resultado o solicitudes de reprogramación.',
        'No hay suficientes participantes para generar la copa. Se necesitan al menos 4.',
        'La Copa se genera desde la clasificación oficial de Liga: oficializa antes la Liga.',
        'La Liga oficial vigente no dispone de evidencia v2 verificable para generar la Copa.',
        'La evidencia oficial de Liga no es coherente con la categoría; no se puede generar la Copa.',
        'No hay suficientes participantes disponibles para generar la copa. Se necesitan al menos 4.',
        'El cuadro de Copa no dispone de procedencia acreditada.',
        'No existen semifinales.',
        'Las semifinales no están correctamente definidas.',
        'Las semifinales deben estar validadas antes de generar la final.',
        'Las semifinales deben estar validadas o resueltas antes de generar la final.',
        'Una doble retirada en semifinal impide generar las fases posteriores.',
        'Las semifinales no pueden terminar en empate.',
        'No se pueden repartir puntos para un partido empatado.',
        'Define el género de la categoría antes de generar la Copa.',
        'No se puede regenerar o eliminar la Copa: existe historial de resultados oficiales de Copa.',
        'No se puede reemplazar o eliminar la Copa: hay resultados o cambios de estado con historia que debe conservarse.',
        'No se puede reemplazar o eliminar la Copa: hay informes de resultado o solicitudes de reprogramación.',
        'Define las fechas de inicio y fin del campeonato antes de generar el calendario.',
        'La fecha de fin del campeonato es menor que la duración requerida. Revisa la fecha de fin del campeonato y ten en cuenta las dos semanas reservadas para la Copa.',
        'No hay suficientes huecos libres para programar todas las categorías.',
        'No existe una asignación completa con las pistas libres y las restricciones de las categorías. Revisa la ocupación y la configuración de pistas.',
        'La retirada de un participante protege este partido y su historial.',
        CompetitionWithdrawalGuard::PROTECTED_MATCH,
        CompetitionWithdrawalGuard::PROTECTED_CUP_MATCH,
        'La pista seleccionada no existe.',
        MatchScheduleTimePolicy::NON_CANONICAL_MESSAGE,
    ];

    public const NOT_STARTED = 'El cambio de calendario no se ha iniciado. No se han realizado cambios en esta operación';

    public const ROLLED_BACK = 'No se pudo completar el cambio de calendario. Los cambios de base de datos se han revertido';

    public const ROLLBACK_UNCONFIRMED = 'No se ha podido confirmar la reversión del cambio de calendario. Requiere revisión administrativa. No repitas la operación';

    public const COMMIT_UNCERTAIN = 'No se ha podido confirmar si se completó el cambio de calendario. Requiere revisión administrativa. No repitas la operación';

    public const COMMITTED = 'El cambio de calendario se ha confirmado, pero una tarea posterior ha fallado. Requiere revisión administrativa. No repitas la operación';

    public const TECHNICAL = 'No se pudo confirmar el cambio de calendario. Requiere revisión técnica. No repitas la operación';

    public const CONCURRENCY = 'No se pudo completar el cambio de calendario por un conflicto de concurrencia. Los cambios de base de datos se han revertido';

    /**
     * Call only at the boundary immediately outside run(..., reportPreflightFailure: true).
     * That contract propagates ordinary application causes unchanged ONLY after
     * confirmed rollback without finalization failures. Arbitrary failures belong
     * in technical(), not in this boundary method.
     *
     * @param  array<class-string, int>  $requiredRoots  Exact command identities; no other relation becomes 404.
     */
    public function fromRootFailure(Request $request, Throwable $failure, array $requiredRoots): RedirectResponse
    {
        if ($request->hasSession()) {
            $request->session()->forget('success');
        }
        if ($failure instanceof CompetitionTransactionFailureException) {
            // Authoritative outcome FIRST. Do not search previous for a nicer cause.
            $outcome = $failure->outcome;
            $cause = null;
            $classification = null;
            $cleanRollback = $outcome === 'rolled_back' && $failure->cleanupFailures === []
                && $failure->compensationFailures === [] && $failure->rollbackFailure === null
                && count($failure->operationFailures) === 1;
            if ($cleanRollback && $failure->databaseError === null && $failure->databaseErrorSource === null) {
                $cause = $failure->operationFailures[0];
            } elseif ($cleanRollback && $failure->databaseError === 1062 && $failure->databaseErrorSource === 'e6_connection') {
                // The type alone is NOT proof. Only the original driver error
                // plus the installed schema can establish the exact index.
                $classification = $this->occupancyClassification($failure->operationFailures[0]);
                if ($classification === 'occupancy_confirmed') {
                    $cause = new VenueOccupancyConflictException;
                }
            }
            $message = $cause === null ? null : $this->domainMessage($cause, $requiredRoots);
            $message ??= $cleanRollback && in_array($failure->databaseError, [1213, 1205], true)
                && $failure->databaseErrorSource === 'e6_connection' ? self::CONCURRENCY : self::message($outcome);

            return $this->respond($request, $failure, $outcome, $message, $classification);
        }

        // No wrapper: only exact, reviewed application causes may use E6's
        // ordinary propagation contract. Never infer rollback from arbitrary Throwable.
        $message = $this->domainMessage($failure, $requiredRoots);

        return $this->respond($request, $failure, $message === null ? 'unknown' : 'rolled_back', $message ?? self::TECHNICAL);
    }

    /** Copa only: native absence needs an identity receipt issued by its E6 caller. */
    public function fromCupRootFailure(Request $request, Throwable $failure, array $requiredRoots, GenerateCupService $cup): RedirectResponse
    {
        return $this->fromCertifiedRootFailure($request, $failure, $cup->consumeConfirmedRootAbsence($failure, $requiredRoots));
    }

    /** Liga (D07): only the Championship lookup receipt may become a 404. */
    public function fromLeagueRootFailure(Request $request, Throwable $failure, array $requiredRoots, GenerateLeagueScheduleService $league): RedirectResponse
    {
        return $this->fromCertifiedRootFailure($request, $failure, $league->consumeConfirmedRootAbsence($failure, $requiredRoots));
    }

    private function fromCertifiedRootFailure(Request $request, Throwable $failure, bool $certifiedAbsence): RedirectResponse
    {
        if ($certifiedAbsence) {
            if ($request->hasSession()) {
                $request->session()->forget('success');
            }
            throw $failure;
        }

        // Only the native, certified branch above may produce a 404.
        // B1's missingRoot vocabulary is not provenance for these commands.
        return $this->fromRootFailure($request, $failure, []);
    }

    public function technical(Request $request, Throwable $failure): RedirectResponse
    {
        return $this->respond($request, $failure, 'unknown', self::TECHNICAL);
    }

    public static function message(string $outcome): string
    {
        return match ($outcome) {
            'not_started' => self::NOT_STARTED,
            'rolled_back' => self::ROLLED_BACK,
            'rollback_unconfirmed' => self::ROLLBACK_UNCONFIRMED,
            'commit_uncertain' => self::COMMIT_UNCERTAIN,
            'committed' => self::COMMITTED,
            default => self::TECHNICAL,
        };
    }

    private function domainMessage(Throwable $cause, array $requiredRoots): ?string
    {
        // Never expose an SQL wrapper or an arbitrary nested domain message.
        for ($previous = $cause; $previous; $previous = $previous->getPrevious()) {
            if ($previous instanceof PDOException || $previous instanceof CompetitionTransactionFailureException) {
                return null;
            }
        }
        if ($cause instanceof ScheduleMutationConflictException) {
            if ($cause->reason === 'missing_root') {
                if (in_array($cause->missingModel, [Championship::class, Category::class], true)
                    && ($requiredRoots[$cause->missingModel] ?? null) === $cause->missingId) {
                    throw (new ModelNotFoundException)->setModel($cause->missingModel, [$cause->missingId]);
                }

                return null;
            }

            return $cause->getMessage();
        }
        // Existing generators explicitly use these domain types. Exact classes
        // prevent unrelated RuntimeException/InvalidArgument subclasses leaking SQL.
        // A conflict carrying a SQL cause is only accepted through the attributed
        // 1062 branch above, never through ordinary propagation.
        if (($cause::class === VenueOccupancyConflictException::class && $cause->getMessage() === VenueOccupancyConflictException::MESSAGE
            && $cause->databaseCause === null)
            || ($cause::class === CategoryArchivedException::class && $cause->getMessage() === CategoryArchivedException::MESSAGE)
            || ($cause::class === OfficialResultMutationBlockedException::class && $cause->getMessage() === OfficialResultMutationBlockedException::MESSAGE)
            || ($cause::class === OfficialResultHistoryDeletionBlockedException::class && $cause->getMessage() === OfficialResultHistoryDeletionBlockedException::MESSAGE)
            || (in_array($cause::class, [ScheduleGenerationException::class, InvalidArgumentException::class], true)
                && $this->isSportsMessage($cause->getMessage()))) {
            return $cause->getMessage();
        }

        return null;
    }

    private function isSportsMessage(string $message): bool
    {
        if (in_array($message, self::SPORTS_MESSAGES, true)) {
            return true;
        }
        foreach ([
            '~\ALa categoría [1-9][0-9]* debe tener entre 2 y 10 participantes aprobados para generar la liga\.\z~u',
            '~\AClasifica el grupo de edad de la categoría [1-9][0-9]* antes de generar la (liga|Copa)\.\z~u',
            '~\AFaltan pistas requeridas para la categoría [1-9][0-9]*: [1-6](, [1-6])*\. Configura sus números de pista\.\z~u',
            '~\AFalta la pista [1-6] obligatoria para la Final\. Configura su número de pista\.\z~u',
            '~\ANo hay pistas permitidas libres para (semifinales|Final \(pistas [1-6](, [1-6])*\)|3º y 4º puesto) en el viernes reservado de Copa\. Revisa la ocupación y los números de pista\.\z~u',
        ] as $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return true;
            }
        }
        if (preg_match('~\AJornada [1-9][0-9]*: (.+)\z~u', $message, $parts) === 1) {
            return in_array($parts[1], [
                'No hay suficientes huecos libres para programar todas las categorías.',
                'No existe una asignación completa con las pistas libres y las restricciones de las categorías. Revisa la ocupación y la configuración de pistas.',
            ], true);
        }

        return false;
    }

    /**
     * Sanitized, closed vocabulary for server diagnostics only. Called solely
     * after a clean confirmed rollback attributed by E6 as a 1062.
     */
    private function occupancyClassification(Throwable $operation): string
    {
        $query = $operation instanceof QueryException ? $operation
            : ($operation::class === VenueOccupancyConflictException::class ? $operation->databaseCause : null);
        if ($query === null) {
            return 'driver_cause_missing';
        }
        $occupancy = app(VenueOccupancyService::class);
        if (! $occupancy->isOccupancyViolation($query)) {
            return 'other_constraint';
        }
        if (! is_string($query->connectionName) || $query->connectionName === '') {
            return 'schema_unverified';
        }
        try {
            // Outside the finished root, read-only and autocommit. Never touch
            // an ambient transaction; an unknown connection name fails closed.
            $connection = DB::connection($query->connectionName);
            if ($connection->transactionLevel() !== 0) {
                return 'schema_unverified';
            }

            return $occupancy->installedIndexIsUnambiguous($connection) ? 'occupancy_confirmed' : 'schema_mismatch';
        } catch (Throwable) {
            return 'schema_unverified';
        }
    }

    private function respond(Request $request, Throwable $failure, string $outcome, string $message, ?string $classification = null): RedirectResponse
    {
        $incident = (string) Str::uuid();
        $diagnostic = ['code' => 'schedule_mutation_failed', 'outcome' => $outcome, 'incident_id' => $incident, 'retryable' => false];
        $context = [...$diagnostic, 'exception' => $failure];
        if ($failure instanceof CompetitionTransactionFailureException) {
            $context += ['databaseError' => $failure->databaseError, 'databaseErrorSource' => $failure->databaseErrorSource,
                'operationFailures' => $failure->operationFailures, 'cleanupFailures' => $failure->cleanupFailures,
                'compensationFailures' => $failure->compensationFailures, 'rollbackFailure' => $failure->rollbackFailure];
        }
        if ($classification !== null) {
            $context['occupancyClassification'] = $classification;
        }
        try {
            Log::error('Fallo en cambio de calendario E6.', $context);
        } catch (Throwable $loggingFailure) {
            // Retain the structured failure collections and correlation, but
            // never serialize messages, SQL, traces or paths into this fallback.
            error_log('E6 schedule reporting failure: '.json_encode($this->diagnosticTypes([
                ...$context, 'loggingFailure' => $loggingFailure,
            ]), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        }
        $target = $request->headers->get('referer');
        $base = $request->getSchemeAndHttpHost();
        // Keep Blade back navigation only for this origin's administrative pages.
        if (! is_string($target) || ! str_starts_with($target, $base.'/admin/')) {
            $target = route('admin.seasons.index');
        }
        $response = redirect()->to($target);
        if ($request->hasSession()) {
            $response->setSession($request->session());
            $request->session()->forget('success');
        }
        $response->headers->set('X-Galotxas-Schedule-Outcome', $outcome);
        $response->headers->set('X-Galotxas-Incident-Id', $incident);

        return $response->with('error', $message)->with('schedule_mutation_diagnostic', $diagnostic);
    }

    private function diagnosticTypes(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 8) {
            return ['truncated' => true];
        }
        if ($value instanceof VenueOccupancyConflictException) {
            return ['type' => $value::class, 'databaseCause' => $this->diagnosticTypes($value->databaseCause, $depth + 1),
                'previous' => $this->diagnosticTypes($value->getPrevious(), $depth + 1)];
        }
        if ($value instanceof Throwable) {
            return ['type' => $value::class, 'previous' => $this->diagnosticTypes($value->getPrevious(), $depth + 1)];
        }
        if (is_array($value)) {
            return array_map(fn ($item) => $this->diagnosticTypes($item, $depth + 1), $value);
        }

        return $value;
    }
}
