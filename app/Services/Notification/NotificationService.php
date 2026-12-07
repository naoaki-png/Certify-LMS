<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use App\Notifications\AdminAnnouncement;
use App\Notifications\BusinessNotification;
use App\Notifications\ChatMessageReceived;
use App\Notifications\MeetingCanceled;
use App\Notifications\MeetingReserved;
use App\Notifications\QaReplyReceived;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 業務イベントの通知(アプリ内 + メール)を、業務処理が確定した後に送るサービス。
 *
 * - 呼び出し側(Controller)が DB::transaction を抜けた後に呼ぶ。トランザクションの中では呼ばない
 * - 宛先ごと・channel ごと(database / mail)に try/catch し、結果を別々にログへ残す。
 *   どちらが失敗しても例外は外に出さない(業務処理は取り消さない)
 * - 配信対象: 受講生・コーチで、状態が「受講中」のユーザーだけ。管理者・操作した本人は対象外
 * - メールは同期送信(キューは使わない)
 */
class NotificationService
{
    /** @var array<int, string> */
    private const CHANNELS = ['database', 'mail'];

    public function chatMessagePosted(ChatMessage $message, User $sender): void
    {
        $recipients = User::query()
            ->whereIn('id', ChatMember::query()->where('chat_room_id', $message->chat_room_id)->select('user_id'))
            ->get();

        $this->deliver(new ChatMessageReceived($message, $sender), $recipients, $sender);
    }

    public function qaReplyPosted(QaReply $reply, User $replier): void
    {
        $reply->loadMissing('qaThread.user');

        $this->deliver(new QaReplyReceived($reply, $replier), collect([$reply->qaThread->user]), $replier);
    }

    public function meetingReserved(Meeting $meeting): void
    {
        $meeting->loadMissing(['student', 'coach']);

        $this->deliver(new MeetingReserved($meeting), collect([$meeting->coach]), $meeting->student);
    }

    public function meetingCanceled(Meeting $meeting, User $actor): void
    {
        $meeting->loadMissing(['student', 'coach']);

        $counterpart = $actor->id === $meeting->coach_id ? $meeting->student : $meeting->coach;

        $this->deliver(new MeetingCanceled($meeting, $actor), collect([$counterpart]), $actor);
    }

    /**
     * 管理者お知らせを配信する。
     *
     * @param Collection<int, User> $recipients
     *
     * @return int アプリ内通知を作れた件数
     */
    public function announcementDispatched(Announcement $announcement, Collection $recipients, User $actor): int
    {
        return $this->deliver(new AdminAnnouncement($announcement), $recipients, $actor);
    }

    /**
     * @param Collection<int, User|null> $candidates
     *
     * @return int アプリ内通知を作れた件数
     */
    private function deliver(BusinessNotification $notification, Collection $candidates, User $actor): int
    {
        $recipients = $candidates
            ->filter(fn (?User $user) => $user !== null && $this->isDeliverable($user, $actor))
            ->unique('id');

        $stored = 0;

        foreach ($recipients as $recipient) {
            // 宛先ごとに別の通知 ID(ULID)を振る。
            $perRecipient = clone $notification;
            $perRecipient->id = (string) Str::ulid();

            foreach (self::CHANNELS as $channel) {
                if ($this->sendOnChannel($perRecipient, $recipient, $channel) && $channel === 'database') {
                    $stored++;
                }
            }
        }

        return $stored;
    }

    private function isDeliverable(User $user, User $actor): bool
    {
        return $user->id !== $actor->id
            && in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $user->status === UserStatus::InProgress;
    }

    private function sendOnChannel(BusinessNotification $notification, User $recipient, string $channel): bool
    {
        $context = [
            'channel' => $channel,
            'notification_type' => $notification->notificationType(),
            'notification_id' => $notification->id,
            'recipient_id' => $recipient->id,
        ];

        try {
            $recipient->notifyNow($notification, [$channel]);
            Log::info('notification.sent', $context);

            return true;
        } catch (Throwable $e) {
            Log::error('notification.failed', $context + ['error' => $e->getMessage()]);

            return false;
        }
    }
}
