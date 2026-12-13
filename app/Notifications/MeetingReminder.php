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
    private readonly string $meetingId;

    private readonly string $scheduledAt;

    private readonly string $certificationName;

    private readonly ?string $topic;

    private readonly ?string $meetingUrl;

    public function __construct(
        Meeting $meeting,
        private readonly MeetingReminderWindow $window,
    ) {
        $this->meetingId = $meeting->id;
        $this->scheduledAt = $meeting->scheduled_at->format('Y/m/d H:i');
        $this->certificationName = $meeting->enrollment?->certification?->name ?? '-';
        $this->topic = $meeting->topic;
        $this->meetingUrl = $meeting->meeting_url_snapshot;
    }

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
        return "日時: {$this->scheduledAt} / 資格: {$this->certificationName}";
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
        return ['meetings.show', ['meeting' => $this->meetingId]];
    }

    /**
     * 同じ面談・同じ窓のリマインダーを、この通知とは別の ID で受け取っていれば true。
     * (自分自身の ID を除くのは、再試行で「アプリ内は作成済み・メールだけ残り」のときに止めないため)
     */
    public function alreadyDelivered(User $notifiable): bool
    {
        return $notifiable->notifications()
            ->where('type', self::class)
            ->where('data->meeting_id', $this->meetingId)
            ->where('data->reminder_window', $this->window->value)
            ->when($this->id !== null, fn ($query) => $query->whereKeyNot($this->id))
            ->exists();
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + [
            'meeting_id' => $this->meetingId,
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
                'scheduledAt' => $this->scheduledAt,
                'certificationName' => $this->certificationName,
                'topic' => $this->topic,
                'meetingUrl' => $this->meetingUrl,
                'url' => route('meetings.show', $this->meetingId),
            ]);
    }
}
