<?php

namespace App\Http\Responses;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionCleanupFailureException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Services\OfficialResultProtectedDeletionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use SplObjectStorage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Local D01/D02 adapter; negotiation and other deletion endpoints stay unchanged. */
final class CategoryDeletionResponse
{
    public const ROLLED_BACK = 'No se pudo eliminar la categoría. Los cambios de base de datos se han revertido.';

    public const ROLLBACK_UNCONFIRMED = 'No se ha podido confirmar la reversión de la operación. Requiere revisión administrativa. No repitas el borrado.';

    public const COMMIT_UNCERTAIN = 'No se ha podido confirmar si se completó el borrado. Requiere revisión administrativa. No repitas el borrado.';

    public const COMMITTED = 'La categoría se ha eliminado, pero una tarea posterior ha fallado. Requiere revisión administrativa. No repitas el borrado.';

    public function delete(Request $request, Category $category, OfficialResultProtectedDeletionService $deletions): ?Response
    {
        try {
            $deletions->deleteCategory($category);

            return null;
        } catch (CategoryDeletionConflictException|OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException $conflict) {
            return $this->failure($request, $category, $conflict->getMessage(), 409);
        } catch (CompetitionTransactionFailureException $failure) {
            // Diagnostic collections are independent. Never unwrap a domain
            // cause if another operation, compensation or restoration also failed.
            $diagnostics = [
                'category_id' => $category->id,
                'outcome' => $failure->outcome,
                'databaseError' => $failure->databaseError,
                'databaseErrorSource' => $failure->databaseErrorSource,
                'operationFailures' => $failure->operationFailures,
                'compensationFailures' => $failure->compensationFailures,
                'rollbackFailure' => $failure->rollbackFailure,
                'cleanupFailures' => $failure->cleanupFailures,
                'exception' => $failure,
            ];
            try {
                Log::error('Fallo en borrado directo de categoría E6.', $diagnostics);
            } catch (Throwable $loggingFailure) {
                // A broken reporting adapter must not replace an authoritative
                // COMMIT/ROLLBACK response. Retain diagnostics in PHP's error log.
                error_log('E6 category deletion reporting failure: '.json_encode($this->diagnosticValue([
                    ...$diagnostics, 'loggingFailure' => $loggingFailure,
                ], new SplObjectStorage), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            }
            if ($failure->outcome === 'rolled_back' && $failure->databaseError === null
                && $failure->databaseErrorSource === null && $failure->compensationFailures === []
                && $failure->rollbackFailure === null && $failure->cleanupFailures === []
                && count($failure->operationFailures) === 1) {
                $operation = $failure->operationFailures[0];
                if ($operation instanceof ModelNotFoundException) {
                    throw $operation;
                }
                if ($operation instanceof CategoryDeletionConflictException
                    || $operation instanceof OfficialResultMutationBlockedException
                    || $operation instanceof OfficialResultHistoryDeletionBlockedException) {
                    return $this->failure($request, $category, $operation->getMessage(), 409);
                }
            }
            $message = match ($failure->outcome) {
                'committed' => self::COMMITTED,
                'rolled_back' => self::ROLLED_BACK,
                'commit_uncertain' => self::COMMIT_UNCERTAIN,
                default => self::ROLLBACK_UNCONFIRMED,
            };

            return $this->failure($request, $category, $message, 500);
        }
    }

    private function diagnosticValue(mixed $value, SplObjectStorage $seen): mixed
    {
        if ($value instanceof Throwable) {
            if ($seen->contains($value)) {
                return ['exception_ref' => $seen[$value]];
            }
            $seen[$value] = count($seen) + 1;
            $diagnostic = ['exception_id' => $seen[$value], 'type' => $value::class,
                'message' => $value->getMessage(), 'trace' => $value->getTraceAsString(),
                'previous' => $this->diagnosticValue($value->getPrevious(), $seen)];
            if ($value instanceof CompetitionCleanupFailureException) {
                $diagnostic['failures'] = $this->diagnosticValue($value->failures, $seen);
            }

            return $diagnostic;
        }
        if (is_array($value)) {
            return array_map(fn ($item) => $this->diagnosticValue($item, $seen), $value);
        }

        return $value;
    }

    private function failure(Request $request, Category $category, string $message, int $status): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => null], $status);
        }

        // The referring category page may no longer exist after a COMMIT.
        $response = redirect()->route('admin.championships.categories', $category->championship_id);
        if ($request->hasSession()) {
            $response->setSession($request->session());
        }

        return $response->with('error', $message);
    }
}
