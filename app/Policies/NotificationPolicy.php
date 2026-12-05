<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知(Laravel 標準の DatabaseNotification)に対する認可。自分宛の通知だけ閲覧・既読化できる。
 * 管理者は受信対象外で自分宛の通知を持たないため、結果として常に 403 になる。
 * 一覧は認証だけで開ける(自分宛が 0 件なら 0 件の一覧)ので viewAny は持たない。
 */
class NotificationPolicy
{
    public function view(User $user, DatabaseNotification $notification): bool
    {
        return $this->isOwner($user, $notification);
    }

    public function markAsRead(User $user, DatabaseNotification $notification): bool
    {
        return $this->isOwner($user, $notification);
    }

    private function isOwner(User $user, DatabaseNotification $notification): bool
    {
        return $notification->notifiable_type === $user->getMorphClass()
            && $notification->notifiable_id === $user->id;
    }
}
