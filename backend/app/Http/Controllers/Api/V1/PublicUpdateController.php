<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicUpdateResource;
use App\Services\PublicUpdatesService;
use Illuminate\Http\JsonResponse;

class PublicUpdateController extends Controller
{
    use ApiResponse;

    /** no-store: hidden or reopened content must disappear on the next read. */
    public function __invoke(PublicUpdatesService $updates): JsonResponse
    {
        return $this->successResponse(PublicUpdateResource::collection($updates->latest()))
            ->header('Cache-Control', 'no-store');
    }
}
