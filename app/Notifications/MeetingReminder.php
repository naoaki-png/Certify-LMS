<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\MeetingReminderWindow;
use App\Models\Meeting;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * 面談リマインダー(受講生・担当コーチ宛)。遷移先は面談詳細。
 * `meeting_id` と `reminder_window` は、二重配信を防ぐ判定にも使う。
 */
final class MeetingReminder extends BusinessNotification
{
    public function __construct(
        private readonly Meeting $meeting,
        private readonly MeetingReminderWindow $window,
    ) {}

    public function notificationType(): string
    {
        return 'meeting_reminder';
    }

    public function title(): string
    {
        return match ($this->window) {
            MeetingReminderWindow::Eve => '明日は面談の予定があります',
            MeetingReminderWindow::OneHourBefore => 'まもなく面談が始まります',
        };
    }

    public function message(): string
    {
        return "日時: {$this->scheduledAt()} / 資格: {$this->certificationName()}";
    }

    public function mailSubject(): string
    {
        return match ($this->window) {
            MeetingReminderWindow::Eve => '【前日】面談のリマインダー',
            MeetingReminderWindow::OneHourBefore => '【1時間前】面談のリマインダー',
        };
    }

    public function target(User $notifiable): array
    {
        return ['meetings.show', ['meeting' => $this->meeting->id]];
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + [
            'meeting_id' => $this->meeting->id,
            'reminder_window' => $this->window->value,
        ];
    }

    /**
     * 相談内容の改行を保つため、専用のテンプレートを使う。
     */
    public function toMail(object $notifiable): MailMessage
    {
        /** @var User $notifiable */
        return (new MailMessage)
            ->subject('【Certify LMS】'.$this->mailSubject())
            ->view('emails.meeting-reminder', [
                'name' => $notifiable->name,
                'title' => $this->title(),
                'scheduledAt' => $this->scheduledAt(),
                'certificationName' => $this->certificationName(),
                'topic' => $this->meeting->topic,
                'meetingUrl' => $this->meeting->meeting_url_snapshot,
                'url' => route('meetings.show', $this->meeting->id),
            ]);
    }

    private function scheduledAt(): string
    {
        return $this->meeting->scheduled_at->format('Y/m/d H:i');
    }

    private function certificationName(): string
    {
        return $this->meeting->enrollment?->certification?->name ?? '-';
    }
}
