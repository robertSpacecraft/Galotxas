<?php

namespace App\Http\Resources;

use App\Services\CompetitionScheduleDateTimeFormatter;
use App\Services\CupCompetition\CupMatchSportingState;
use App\Services\LeagueCompetition\LeagueMatchWithdrawalState;
use App\Services\PublicPlayerIdentityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ParticipantMatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sporting = CupMatchSportingState::project($this->resource);
        $isValidated = ($this->status?->value ?? $this->status) === 'validated'
            && ! CupMatchSportingState::isResolved($this->resource);

        return [
            'id' => $this->id,
            ...($sporting === null ? [] : ['cup_sporting_state' => $sporting]),
            ...(($league = LeagueMatchWithdrawalState::project($this->resource)) === null ? [] : ['league_withdrawal' => $league]),
            'scheduled_date' => CompetitionScheduleDateTimeFormatter::format($this->scheduled_date),
            'status' => $this->status?->value,
            'home_score' => $isValidated ? $this->home_score : null,
            'away_score' => $isValidated ? $this->away_score : null,

            'home_entry' => $this->whenLoaded('homeEntry', function () {
                return $this->transformEntry($this->homeEntry);
            }),

            'away_entry' => $this->whenLoaded('awayEntry', function () {
                return $this->transformEntry($this->awayEntry);
            }),

            'winner_entry' => $this->whenLoaded('winnerEntry', function () use ($isValidated) {
                return $isValidated && $this->winnerEntry
                    ? $this->transformEntry($this->winnerEntry)
                    : null;
            }),

            'venue' => $this->whenLoaded('venue', function () {
                return [
                    'id' => $this->venue?->id,
                    'name' => $this->venue?->name,
                ];
            }),

            'round' => $this->whenLoaded('round', function () {
                return [
                    'id' => $this->round?->id,
                    'name' => $this->round?->name,
                    'stage' => $this->round?->stage,
                    'category' => $this->round?->relationLoaded('category') && $this->round?->category
                        ? [
                            'id' => $this->round->category->id,
                            'name' => $this->round->category->name,
                            'archived_at' => $this->round->category->archived_at
                                ? CarbonImmutable::parse($this->round->category->archived_at, 'UTC')->toISOString() : null,
                            'championship' => $this->round->category->relationLoaded('championship')
                                && $this->round->category->championship
                                ? [
                                    'id' => $this->round->category->championship->id,
                                    'name' => $this->round->category->championship->name,
                                    'season' => $this->round->category->championship->relationLoaded('season')
                                        && $this->round->category->championship->season
                                        ? [
                                            'id' => $this->round->category->championship->season->id,
                                            'name' => $this->round->category->championship->season->name,
                                        ]
                                        : null,
                                ]
                                : null,
                        ]
                        : null,
                ];
            }),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function transformEntry($entry): ?array
    {
        if (! $entry) {
            return null;
        }

        return [
            'id' => $entry->id,
            'entry_type' => $entry->entry_type,
            // G0.4: present only for a withdrawn entry; the existing contract is unchanged.
            ...($entry->status === 'withdrawn' ? ['withdrawn' => true] : []),
            'public_display_name' => app(PublicPlayerIdentityService::class)->entryDisplayName($entry),
            'player' => $entry->relationLoaded('player') && $entry->player
                ? [
                    'id' => $entry->player->id,
                    'name' => $entry->player->user?->name,
                    'lastname' => $entry->player->user?->lastname,
                    'nickname' => $entry->player->nickname,
                ]
                : null,
            'team' => $entry->relationLoaded('team') && $entry->team
                ? [
                    'id' => $entry->team->id,
                    'name' => $entry->team->name,
                    'players' => $entry->team->relationLoaded('players')
                        ? $entry->team->players->map(function ($player) {
                            return [
                                'id' => $player->id,
                                'name' => $player->user?->name,
                                'lastname' => $player->user?->lastname,
                                'nickname' => $player->nickname,
                                'role_in_team' => $player->pivot?->role_in_team,
                            ];
                        })->values()
                        : [],
                ]
                : null,
        ];
    }
}
