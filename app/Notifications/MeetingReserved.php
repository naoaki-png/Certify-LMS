<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Meeting;
use App\Models\User;

/**
 * 面談予約(担当コーチ宛)。遷移先は面談一覧(面談詳細ではない)。
 */
final class MeetingReserved extends BusinessNotification
{
    private readonly string $studentName;

    private readonly string $scheduledAt;

    public function __construct(Meeting $meeting)
    {
        $this->studentName = $meeting->student->name;
        $this->scheduledAt = $meeting->scheduled_at->format('Y/m/d H:i');
    }

    public function notificationType(): string
    {
        return 'meeting_reserved';
    }

    public function title(): string
    {
        return "{$this->studentName} さんが面談を予約しました";
    }

    public function message(): string
    {
        return "日時: {$this->scheduledAt}";
    }

    public function mailSubject(): string
    {
        return '面談が予約されました';
    }

    public function target(User $notifiable): array
    {
        return $this->meetingIndexTarget($notifiable);
    }
}
