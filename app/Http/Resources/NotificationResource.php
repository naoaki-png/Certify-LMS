<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Notification\NotificationTargetResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/**
 * 通知ポップオーバーの 1 行分。文言の選び方は通知一覧の行(notification-row)と同じ。
 *
 * @mixin DatabaseNotification
 */
class NotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $data = is_array($this->data) ? $this->data : [];

        return [
            'id' => $this->id,
            'title' => $data['title'] ?? '通知',
            'message' => $data['message'] ?? ($data['body_preview'] ?? ''),
            'is_unread' => $this->read_at === null,
            'created_at' => $this->created_at?->toIso8601String(),
            'created_at_label' => $this->created_at?->diffForHumans() ?? '',
            // 遷移先が無い・組み立てられない通知は、画面の既読化と同じく通知一覧へ。
            'url' => app(NotificationTargetResolver::class)->resolve($this->resource) ?? route('notifications.index'),
        ];
    }
}
