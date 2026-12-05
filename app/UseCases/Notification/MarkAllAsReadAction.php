<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use App\Models\User;

/**
 * 自分宛の未読をすべて既読にする。表示中のページ・絞り込みには依存しない。
 * 他人宛は触らない(自分の通知リレーション経由で更新する)。
 */
final class MarkAllAsReadAction
{
    public function __invoke(User $user): int
    {
        return $user->unreadNotifications()->update(['read_at' => now()]);
    }
}
