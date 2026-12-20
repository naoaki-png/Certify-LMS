<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\IndexRequest;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\UseCases\Notification\IndexAction;
use App\UseCases\Notification\MarkAllAsReadAction;
use App\UseCases\Notification\MarkAsReadAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知の JSON API(ベルのポップオーバー用)。Sanctum の Cookie 認証で保護し、本人の通知だけを扱う。
 * 一覧・既読化の処理と認可は、通知一覧画面(App\Http\Controllers\NotificationController)と共通。
 */
class NotificationController extends Controller
{
    /**
     * 最新 20 件(IndexAction::PER_PAGE)と未読件数。管理者は自分宛の通知を持たないため 0 件になる。
     */
    public function index(IndexRequest $request, IndexAction $action): AnonymousResourceCollection
    {
        $result = $action($request->user(), $request->validated('tab') ?? 'all');

        // ポップオーバーにページ送りは無いので、ページ情報は返さない。
        return NotificationResource::collection($result['notifications']->getCollection())
            ->additional($this->unreadCount($result['unreadCount']));
    }

    public function markAsRead(
        Request $request,
        DatabaseNotification $notification,
        MarkAsReadAction $action,
    ): NotificationResource {
        $this->authorize('markAsRead', $notification);

        $action($notification);

        return NotificationResource::make($notification)
            ->additional($this->unreadCount($this->countUnread($request->user())));
    }

    public function markAllAsRead(Request $request, MarkAllAsReadAction $action): JsonResponse
    {
        $action($request->user());

        return response()->json($this->unreadCount($this->countUnread($request->user())));
    }

    private function countUnread(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    /**
     * @return array{meta: array{unread_count: int}}
     */
    private function unreadCount(int $count): array
    {
        return ['meta' => ['unread_count' => $count]];
    }
}
