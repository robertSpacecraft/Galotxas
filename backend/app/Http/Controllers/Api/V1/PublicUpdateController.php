<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\MarkClubUpdatesSeenRequest;
use App\Http\Resources\PublicUpdateResource;
use App\Services\ClubUpdateViewService;
use App\Services\PublicUpdatesService;
use Illuminate\Http\JsonResponse;

class PublicUpdateController extends Controller
{
    use ApiResponse;

    /** no-store: hidden or reopened content must disappear on the next read. */
    public function index(PublicUpdatesService $updates): JsonResponse
    {
        return $this->successResponse(PublicUpdateResource::collection($updates->latest()))
            ->header('Cache-Control', 'no-store');
    }

    /** Only the authenticated account. Whatever was published after `until` stays pending. */
    public function markSeen(MarkClubUpdatesSeenRequest $request, ClubUpdateViewService $views): JsonResponse
    {
        $views->markSeen($request->user(), $request->until());

        return $this->successResponse(['has_new_club_updates' => $views->hasNew($request->user())])
            ->header('Cache-Control', 'no-store');
    }
}
