<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * 自分宛の通知一覧(新着順 = created_at 降順、同時刻は id 降順 / 20 件ごと)と未読件数。
 * 管理者は自分宛の通知を持たないので、結果は常に 0 件になる。
 */
final class IndexAction
{
    public const PER_PAGE = 20;

    /**
     * @return array{notifications: LengthAwarePaginator, unreadCount: int}
     */
    public function __invoke(User $user, string $tab): array
    {
        $query = $tab === 'unread' ? $user->unreadNotifications() : $user->notifications();

        return [
            'notifications' => $query
                ->reorder()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString(),
            'unreadCount' => $user->unreadNotifications()->count(),
        ];
    }
}
