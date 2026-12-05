<?php

declare(strict_types=1);

namespace App\Services\Notification;

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * 通知の遷移先 URL を、発火時点で保存した「ルート名 + パラメータ」から解決する。
 * ルートが存在しない・URL を組み立てられない場合は null(呼び出し側で通知一覧へ戻す)。
 * 遷移先が削除済み・閲覧権限なしの場合の 403 / 404 は、遷移先の画面側で通常どおり判定される。
 */
class NotificationTargetResolver
{
    public function resolve(DatabaseNotification $notification): ?string
    {
        $data = is_array($notification->data) ? $notification->data : [];
        $name = $data['route_name'] ?? null;

        if (! is_string($name) || ! Route::has($name)) {
            return null;
        }

        $params = is_array($data['route_params'] ?? null) ? $data['route_params'] : [];

        try {
            return route($name, $params);
        } catch (Throwable) {
            return null;
        }
    }
}
