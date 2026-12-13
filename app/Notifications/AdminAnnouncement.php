<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;

/**
 * 管理者お知らせ。遷移先の業務画面が無いので、通知詳細で本文の全文を読ませる。
 */
class AdminAnnouncement extends BusinessNotification
{
    private readonly string $announcementTitle;

    private readonly string $body;

    public function __construct(Announcement $announcement)
    {
        $this->announcementTitle = $announcement->title;
        $this->body = $announcement->body;
    }

    public function notificationType(): string
    {
        return 'admin_announcement';
    }

    public function title(): string
    {
        return $this->announcementTitle;
    }

    /** 一覧に出す抜粋。 */
    public function message(): string
    {
        return Str::limit(str_replace("\n", ' ', $this->body), 100);
    }

    public function mailSubject(): string
    {
        return $this->announcementTitle;
    }

    public function target(User $notifiable): array
    {
        return ['notifications.show', ['notification' => (string) $this->id]];
    }

    public function toArray(object $notifiable): array
    {
        return parent::toArray($notifiable) + ['body' => $this->body];
    }

    /**
     * 共通の組み立て(line)は改行がつぶれるため、お知らせ専用のテンプレートを使う。
     */
    public function toMail(object $notifiable): MailMessage
    {
        /** @var User $notifiable */
        return (new MailMessage)
            ->subject('【Certify LMS】'.$this->mailSubject())
            ->view('emails.announcement', [
                'name' => $notifiable->name,
                'title' => $this->announcementTitle,
                'body' => $this->body,
                'url' => route('notifications.show', (string) $this->id),
            ]);
    }
}
