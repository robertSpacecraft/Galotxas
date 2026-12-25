<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateGameMatchRequest;
use App\Models\Category;
use App\Models\GameMatch;
use App\Services\MatchResultService;
use App\Services\MatchScheduleTimePolicy;
use InvalidArgumentException;

class GameMatchController extends Controller
{
    public function update(
        UpdateGameMatchRequest $request,
        Category $category,
        GameMatch $match,
        MatchResultService $matchResultService,
        MatchScheduleTimePolicy $timePolicy,
    ) {
        $match->loadMissing('round');

        if ($match->round->category_id !== $category->id) {
            abort(404);
        }

        $validated = $request->validated();

        $scheduledAt = $timePolicy->fromHumanInput(
            $validated['scheduled_date'],
            $validated['scheduled_time'],
        );

        if (
            $match->scheduled_date !== null
            && $match->scheduled_date->format('Y-m-d H:i') === $scheduledAt->format('Y-m-d H:i')
        ) {
            $scheduledAt = $match->scheduled_date->copy();
        }

        $homeScore = $validated['home_score'] !== null ? (int) $validated['home_score'] : null;
        $awayScore = $validated['away_score'] !== null ? (int) $validated['away_score'] : null;
        $status = $validated['status'];

        try {
            $matchResultService->updateFromAdmin(
                $match,
                $category->id,
                $scheduledAt,
                (int) $validated['venue_id'],
                $status,
                $homeScore,
                $awayScore,
                $request->user(),
                $validated['write_precondition'],
            );
        } catch (InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Partido actualizado correctamente.');
    }
}
