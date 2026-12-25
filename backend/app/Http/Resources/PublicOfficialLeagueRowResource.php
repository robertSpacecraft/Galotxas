<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\ResolvesOfficialSnapshotPublicName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicOfficialLeagueRowResource extends JsonResource
{
    use ResolvesOfficialSnapshotPublicName;

    /**
     * @return array<string, int|string>
     */
    public function toArray(Request $request): array
    {
        return [
            'position' => $this->position,
            'entry_type' => $this->entry_type,
            'public_display_name' => $this->officialSnapshotPublicName($this->effective_public_display_name),
            'played' => $this->played,
            'wins' => $this->wins,
            'losses' => $this->losses,
            'points' => $this->points,
            'games_for' => $this->games_for,
            'games_against' => $this->games_against,
            'games_diff' => $this->games_diff,
        ];
    }
}
