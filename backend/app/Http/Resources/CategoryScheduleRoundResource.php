<?php

namespace App\Http\Resources;

use App\Services\CompetitionScheduleDateTimeFormatter;
use App\Services\CupCompetition\CupMatchSportingState;
use App\Services\LeagueCompetition\LeagueMatchWithdrawalState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryScheduleRoundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'type' => $this->type,
            'phase' => $this->phase,
            'stage' => $this->stage,
            'order' => $this->order,
            'status' => $this->status,
            'matches' => $this->whenLoaded('matches', function () {
                return $this->matches->map(function ($match) {
                    $sporting = CupMatchSportingState::project($match);
                    $isValidated = ($match->status?->value ?? $match->status) === 'validated'
                        && ! CupMatchSportingState::isResolved($match);

                    return [
                        'id' => $match->id,
                        ...($sporting === null ? [] : ['cup_sporting_state' => $sporting]),
                        ...(($league = LeagueMatchWithdrawalState::project($match)) === null ? [] : ['league_withdrawal' => $league]),
                        'scheduled_date' => CompetitionScheduleDateTimeFormatter::format($match->scheduled_date),
                        'status' => $match->status?->value ?? $match->status,
                        'home_score' => $isValidated ? $match->home_score : null,
                        'away_score' => $isValidated ? $match->away_score : null,

                        'home_entry' => $match->homeEntry
                            ? new PublicCompetitionEntryResource($match->homeEntry)
                            : null,
                        'away_entry' => $match->awayEntry
                            ? new PublicCompetitionEntryResource($match->awayEntry)
                            : null,
                        'winner_entry' => $isValidated && $match->winnerEntry
                            ? new PublicCompetitionEntryResource($match->winnerEntry)
                            : null,

                        'venue' => $match->venue ? [
                            'name' => $match->venue->name,
                        ] : null,
                    ];
                })->values();
            }),
        ];
    }
}
