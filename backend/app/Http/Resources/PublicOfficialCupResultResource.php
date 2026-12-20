<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicOfficialCupResultResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $positions = $this->public_cup_positions;

        return [
            'version' => $this->version,
            'officialized_at' => $this->officialized_at->toISOString(),
            'champion' => $positions === null
                ? new PublicOfficialCupWinnerResource($this->cupWinner)
                : [
                    'entry_type' => $positions[0]['entry_type'],
                    'public_display_name' => $positions[0]['public_display_name'],
                ],
            ...($positions === null ? [] : ['source_schema' => 'cup-source-v2', 'positions' => $positions]),
        ];
    }
}
