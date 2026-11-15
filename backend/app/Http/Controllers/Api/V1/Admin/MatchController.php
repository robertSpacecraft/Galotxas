<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\GameMatchStatus;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Exceptions\StaleMatchWritePreconditionException;
use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\MatchResource;
use App\Http\Resources\MatchResultReportResource;
use App\Models\GameMatch;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class MatchController extends Controller
{
    use ApiResponse;

    private const RELATIONS = [
        'homeEntry.player.user', 'homeEntry.team.players.user',
        'awayEntry.player.user', 'awayEntry.team.players.user',
        'winnerEntry.player.user', 'winnerEntry.team.players.user', 'venue',
        'round.category.championship.season', 'resultReports.user', 'resultReports.player',
        'submittedBy', 'validatedBy',
    ];

    public function underReview(MatchWritePrecondition $preconditions): JsonResponse
    {
        $ids = GameMatch::query()->where('status', GameMatchStatus::UNDER_REVIEW->value)
            ->orderByDesc('scheduled_date')->pluck('id');
        $forms = $preconditions->forms($ids, self::RELATIONS);
        $matches = $ids->map(fn ($id) => $forms->get($id)?->match)->filter()
            ->filter(fn ($match) => $match->status === GameMatchStatus::UNDER_REVIEW)->values();

        return $this->successResponse(MatchResource::collection($matches));
    }

    public function showConflict(GameMatch $gameMatch, MatchWritePrecondition $preconditions): JsonResponse
    {
        $gameMatch = $preconditions->form($gameMatch->id, self::RELATIONS)->match;

        return $this->successResponse([
            'match' => new MatchResource($gameMatch),
            'reports' => MatchResultReportResource::collection($gameMatch->resultReports),
            'is_under_review' => $gameMatch->status === GameMatchStatus::UNDER_REVIEW,
        ]);
    }

    public function resolveConflict(
        Request $request,
        GameMatch $gameMatch,
        MatchResultService $matchResultService
    ): JsonResponse {
        $validated = $request->validate([
            'write_precondition' => MatchWritePrecondition::RULES,
            'home_score' => ['required', 'integer', 'min:0'],
            'away_score' => ['required', 'integer', 'min:0'],
        ]);

        try {
            $gameMatch = $matchResultService->resolveConflict(
                $gameMatch,
                $validated['home_score'],
                $validated['away_score'],
                $request->user(),
                $validated['write_precondition'],
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage(), status: $exception instanceof StaleMatchWritePreconditionException || $exception instanceof ResultRevisionIntegrityException ? 409 : 422);
        }

        $gameMatch = app(MatchWritePrecondition::class)->form($gameMatch->id, self::RELATIONS)->match;

        return $this->successResponse(
            [
                'match' => new MatchResource($gameMatch),
                'reports' => MatchResultReportResource::collection($gameMatch->resultReports),
            ],
            'Conflicto resuelto y resultado validado correctamente.'
        );
    }

    public function validateResult(
        Request $request,
        GameMatch $gameMatch,
        MatchResultService $matchResultService
    ): JsonResponse {
        $validated = $request->validate(['write_precondition' => MatchWritePrecondition::RULES]);

        try {
            $gameMatch = $matchResultService->validateExistingResult(
                $gameMatch,
                $request->user(),
                $validated['write_precondition'],
            );
        } catch (InvalidArgumentException $exception) {
            return $this->errorResponse($exception->getMessage(), status: $exception instanceof StaleMatchWritePreconditionException || $exception instanceof ResultRevisionIntegrityException ? 409 : 422);
        }

        $gameMatch = app(MatchWritePrecondition::class)->form($gameMatch->id, self::RELATIONS)->match;

        return $this->successResponse(
            [
                'match' => new MatchResource($gameMatch),
            ],
            'Resultado validado correctamente.'
        );
    }
}
