<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;

/**
 * Google カレンダーのトークン更新に失敗し、連携を解除したことをコーチに知らせて、再連携を促す(Q18)。
 * 遷移先は面談設定(連携ボタンがある画面)。
 */
final class GoogleCalendarReconnectRequired extends BusinessNotification
{
    public function notificationType(): string
    {
        return 'google_calendar_reconnect_required';
    }

    public function title(): string
    {
        return 'Google カレンダーとの連携が切れました';
    }

    public function message(): string
    {
        return 'Google カレンダーにアクセスできなくなったため、連携を解除しました。面談設定からもう一度連携してください。';
    }

    public function mailSubject(): string
    {
        return 'Google カレンダーの再連携をお願いします';
    }

    public function target(User $notifiable): array
    {
        return ['settings.availability.index', []];
    }
}
