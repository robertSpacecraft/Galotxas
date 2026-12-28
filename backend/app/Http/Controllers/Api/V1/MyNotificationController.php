<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\MarkAllNotificationsReadRequest;
use App\Http\Resources\UserNotificationResource;
use App\Services\ClubUpdateViewService;
use App\Services\Notifications\NotificationContextResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Every query starts from the authenticated user's own notifications. */
class MyNotificationController extends Controller
{
    use ApiResponse;

    private const PER_PAGE = 20;

    public function __construct(private readonly NotificationContextResolver $contexts) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        // The relation already orders by created_at; the id breaks ties.
        $page = $user->notifications()->orderByDesc('id')->paginate(self::PER_PAGE);
        $resolved = $this->contexts->resolve($user, $page->items());

        return $this->successResponse(
            UserNotificationResource::collection(array_map(
                fn ($notification): array => ['notification' => $notification, 'resolved' => $resolved[$notification->id] ?? null],
                $page->items(),
            )),
            meta: [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'has_more' => $page->hasMorePages(),
            ]
        )->header('Cache-Control', 'no-store');
    }

    /** Both bell indicators in one read. They are independent: nothing here adds them up. */
    public function unreadCount(Request $request, ClubUpdateViewService $views): JsonResponse
    {
        return $this->successResponse([
            'unread_count' => $request->user()->unreadNotifications()->count(),
            'has_new_club_updates' => $views->hasNew($request->user()),
        ])->header('Cache-Control', 'no-store');
    }

    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();
        // Conditional on the stored row, not on a loaded model: a simultaneous
        // write that waited for it finds it read and keeps the first date.
        $user->unreadNotifications()->reorder()->whereKey($id)->update(['read_at' => now()]);
        $notification = $user->notifications()->whereKey($id)->first();
        if ($notification === null) {
            return $this->errorResponse('Notificación no encontrada.', status: 404)->header('Cache-Control', 'no-store');
        }

        return $this->successResponse(new UserNotificationResource([
            'notification' => $notification,
            'resolved' => $this->contexts->resolve($user, [$notification])[$notification->id] ?? null,
        ]))->header('Cache-Control', 'no-store');
    }

    public function markAllAsRead(MarkAllNotificationsReadRequest $request): JsonResponse
    {
        $request->user()->unreadNotifications()->reorder()
            ->where('created_at', '<=', $request->limit()->format('Y-m-d H:i:s.u'))
            ->update(['read_at' => now()]);

        return $this->successResponse(['unread_count' => $request->user()->unreadNotifications()->count()])
            ->header('Cache-Control', 'no-store');
    }
}
