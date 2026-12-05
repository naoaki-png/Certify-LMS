<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;
use App\Models\User;

/**
 * 面談キャンセル(キャンセルした人の相手方宛)。遷移先は面談一覧(面談詳細ではない)。
 */
final class MeetingCanceled extends BusinessNotification
{
    private readonly string $actorName;

    private readonly string $scheduledAt;

    public function __construct(Meeting $meeting, User $actor)
    {
        $this->actorName = $actor->name;
        $this->scheduledAt = $meeting->scheduled_at->format('Y/m/d H:i');
    }

    public function notificationType(): string
    {
        return 'meeting_canceled';
    }

    public function title(): string
    {
        return "{$this->actorName} さんが面談をキャンセルしました";
    }

    public function message(): string
    {
        return "日時: {$this->scheduledAt}";
    }

    public function mailSubject(): string
    {
        return '面談がキャンセルされました';
    }

    public function target(User $notifiable): array
    {
        return $this->meetingIndexTarget($notifiable);
    }
}
