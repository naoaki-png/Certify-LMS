<?php

declare(strict_types=1);

namespace App\UseCases\Notification;

use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知 1 件を既読にする。既読のものは read_at を上書きしない(既読のまま)。
 */
final class MarkAsReadAction
{
    public function __invoke(DatabaseNotification $notification): void
    {
        $notification->markAsRead();
    }
}
