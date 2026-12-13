<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * 業務イベント(チャット・質問への回答・面談予約/キャンセル/リマインダーなど)の通知の共通部分。
 *
 * - 一覧に出す内容(タイトル・本文・遷移先)は発火時点の値を `data` にそのまま保存する(後から元データが消えても変わらない)
 * - 遷移先は「ルート名 + パラメータ」で保存し、既読化時に URL へ解決する(ルートが無ければ一覧へ戻す)
 * - 送信は SendBusinessNotification ジョブが channel 単位で行う(アプリ内とメールの成否を別々に扱うため)
 * - キューに積むため、モデルそのものではなく、表示に使う値(文字列など)だけを持つ
 */
abstract class BusinessNotification extends Notification
{
    /** 一覧のアイコン分岐(Blade)と一致させる業務上の種別。 */
    abstract public function notificationType(): string;

    abstract public function title(): string;

    abstract public function message(): string;

    abstract public function mailSubject(): string;

    /**
     * 通知先ごとの遷移先。
     *
     * @return array{0: string, 1: array<string, string>}
     */
    abstract public function target(User $notifiable): array;

    /**
     * 同じ内容をすでに受け取っているか。true なら送信ジョブは何も送らない。
     * 既定は false(毎回送る)。二重配信を防ぎたい通知だけが上書きする。
     */
    public function alreadyDelivered(User $notifiable): bool
    {
        return false;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        /** @var User $notifiable */
        [$route, $params] = $this->target($notifiable);

        return [
            'notification_type' => $this->notificationType(),
            'title' => $this->title(),
            'message' => $this->message(),
            'route_name' => $route,
            'route_params' => $params,
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var User $notifiable */
        [$route, $params] = $this->target($notifiable);

        return (new MailMessage)
            ->subject('【Certify LMS】'.$this->mailSubject())
            ->greeting($notifiable->name.' さん')
            ->line($this->title())
            ->line($this->message())
            ->action('関連する画面を開く', route($route, $params))
            ->salutation('Certify LMS 運営チーム');
    }

    /**
     * 面談一覧への遷移先(ロールでルート名が違う)。
     *
     * @return array{0: string, 1: array<string, string>}
     */
    protected function meetingIndexTarget(User $notifiable): array
    {
        return [$notifiable->role === UserRole::Coach ? 'coach.meetings.index' : 'meetings.index', []];
    }
}
