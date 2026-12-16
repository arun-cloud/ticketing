<?php

namespace App\Modules\Ticketing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\InAppNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $limit = (int) $request->query('limit', 20);
        $limit = max(1, min($limit, 100));

        $notifications = InAppNotification::query()
            ->where('user_id', (int) $user->id)
            ->latest('created_at')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $notifications->map(fn (InAppNotification $n) => [
                'id' => (string) $n->id,
                'type' => $n->type,
                'title' => $n->title,
                'message' => $n->message,
                'entityType' => $n->entity_type,
                'entityId' => $n->entity_id,
                'data' => $n->data,
                'read' => $n->read_at !== null,
                'createdAt' => optional($n->created_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $user = $request->user();

        $count = InAppNotification::query()
            ->where('user_id', (int) $user->id)
            ->whereNull('read_at')
            ->count();

        return response()->json(['data' => ['unread' => $count]]);
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $user = $request->user();

        $notification = InAppNotification::query()
            ->where('user_id', (int) $user->id)
            ->findOrFail($id);

        if ($notification->read_at === null) {
            $notification->read_at = now();
            $notification->save();
        }

        return response()->json(['data' => true]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();

        InAppNotification::query()
            ->where('user_id', (int) $user->id)
            ->whereNull('read_at')
            ->update([
                'read_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json(['data' => true]);
    }
}
