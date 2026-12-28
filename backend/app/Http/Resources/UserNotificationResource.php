<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The stored payload is internal: only the resolved projection is published. */
class UserNotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $notification = $this->resource['notification'];

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'created_at' => $notification->created_at->toISOString(),
            'read_at' => $notification->read_at?->toISOString(),
            'context' => $this->resource['resolved']['context'] ?? null,
            'target' => $this->resource['resolved']['target'] ?? null,
        ];
    }
}
