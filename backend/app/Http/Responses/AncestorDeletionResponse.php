<?php

namespace App\Http\Responses;

use App\Exceptions\AncestorDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Championship;
use App\Models\Season;
use App\Services\OfficialResultProtectedDeletionService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use SplObjectStorage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** Local D03-D06 presentation; standard absence and effective Accept negotiation stay intact. */
final class AncestorDeletionResponse
{
    public function delete(Request $request, Season|Championship $ancestor, OfficialResultProtectedDeletionService $deletions): ?Response
    {
        $kind = $ancestor instanceof Season ? 'season' : 'championship';
        try {
            if ($ancestor instanceof Season) {
                $deletions->deleteSeason($ancestor);
            } else {
                $deletions->deleteChampionship($ancestor);
            }
            if ($request->hasSession()) {
                $request->session()->forget('ancestor_deletion_diagnostic');
            }

            return null;
        } catch (AncestorDeletionConflictException|OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException $conflict) {
            return $this->failure($request, $ancestor, $conflict->getMessage(), 409);
        } catch (CompetitionTransactionFailureException $failure) {
            $operational = ['code' => $kind.'_deletion_failed', 'outcome' => $failure->outcome,
                'incident_id' => (string) Str::uuid(), 'retryable' => false];
            $diagnostics = [
                'incident_id' => $operational['incident_id'], 'ancestor_type' => $kind, 'ancestor_id' => $ancestor->id,
                'outcome' => $failure->outcome, 'databaseError' => $failure->databaseError,
                'databaseErrorSource' => $failure->databaseErrorSource, 'operationFailures' => $failure->operationFailures,
                'compensationFailures' => $failure->compensationFailures, 'rollbackFailure' => $failure->rollbackFailure,
                'cleanupFailures' => $failure->cleanupFailures, 'exception' => $failure,
            ];
            try {
                Log::error('Fallo en borrado ancestral E6.', $diagnostics);
            } catch (Throwable $loggingFailure) {
                error_log('E6 ancestor deletion reporting failure: '.json_encode(DeletionFailureDiagnostics::value([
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
                if ($operation instanceof AncestorDeletionConflictException
                    || $operation instanceof OfficialResultMutationBlockedException
                    || $operation instanceof OfficialResultHistoryDeletionBlockedException) {
                    return $this->failure($request, $ancestor, $operation->getMessage(), 409);
                }
            }

            return $this->failure($request, $ancestor, self::message($kind, $failure->outcome), 500, $operational);
        }
    }

    public static function message(string $kind, string $outcome): string
    {
        $entity = $kind === 'season' ? 'la temporada' : 'el campeonato';

        return match ($outcome) {
            'not_started' => CategoryDeletionResponse::NOT_STARTED,
            'rolled_back' => "No se pudo eliminar {$entity}. Los cambios de base de datos se han revertido.",
            'committed' => ($kind === 'season' ? 'La temporada se ha eliminado' : 'El campeonato se ha eliminado').', pero una tarea posterior ha fallado. Requiere revisión administrativa. No repitas el borrado.',
            'commit_uncertain' => CategoryDeletionResponse::COMMIT_UNCERTAIN,
            default => CategoryDeletionResponse::ROLLBACK_UNCONFIRMED,
        };
    }

    private function failure(Request $request, Season|Championship $ancestor, string $message, int $status, ?array $operational = null): Response
    {
        if ($request->hasSession()) {
            $request->session()->forget('success');
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'data' => null,
                ...($operational === null ? [] : ['error' => $operational])], $status);
        }
        $route = 'admin.seasons.index';
        $parameters = [];
        if ($ancestor instanceof Championship) {
            try {
                $seasonId = DB::table('championships')->where('id', $ancestor->id)->value('season_id') ?? $ancestor->season_id;
                if (DB::table('seasons')->where('id', $seasonId)->exists()) {
                    $route = 'admin.seasons.championships';
                    $parameters = [$seasonId];
                }
            } catch (Throwable $navigationFailure) {
                // Navigation cannot change an authoritative transaction outcome.
                try {
                    Log::warning('E6 ancestor deletion used safe navigation fallback.', ['ancestor_id' => $ancestor->id,
                        'incident_id' => $operational['incident_id'] ?? null, 'exception' => $navigationFailure]);
                } catch (Throwable) {
                    error_log('E6 ancestor deletion navigation fallback.');
                }
            }
        }
        $response = redirect()->route($route, $parameters);
        if ($request->hasSession()) {
            $response->setSession($request->session());
        }
        if ($operational !== null) {
            $response->with('ancestor_deletion_diagnostic', $operational);
            $response->headers->set('X-Galotxas-Deletion-Outcome', $operational['outcome']);
            $response->headers->set('X-Galotxas-Incident-Id', $operational['incident_id']);
        } elseif ($request->hasSession()) {
            $request->session()->forget('ancestor_deletion_diagnostic');
        }

        return $response->with('error', $message);
    }
}
