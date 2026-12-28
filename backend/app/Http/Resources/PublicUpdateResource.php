<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicUpdateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->resource['type']->value,
            'occurred_at' => $this->resource['occurred_at']->toISOString(),
            'context' => $this->resource['context'],
            'target' => $this->resource['target'],
        ];
    }
}
