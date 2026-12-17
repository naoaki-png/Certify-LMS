<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\MeetingReminderWindow;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Jobs\SendBusinessNotification;
use App\Models\Announcement;
use App\Models\ChatMember;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use App\Notifications\AdminAnnouncement;
use App\Notifications\BusinessNotification;
use App\Notifications\ChatMessageReceived;
use App\Notifications\GoogleCalendarReconnectRequired;
use App\Notifications\MeetingCanceled;
use App\Notifications\MeetingReminder;
use App\Notifications\MeetingReserved;
use App\Notifications\QaReplyReceived;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * 業務イベントの通知(アプリ内 + メール)を、宛先 1 人につき 1 ジョブとしてキューへ積むサービス。
 *
 * - 呼び出し側(Controller / Action / Command)が DB::transaction を抜けた後に呼ぶ。
 *   トランザクションの中で呼ばれても、ジョブは確定後に積まれる(SendBusinessNotification の afterCommit)
 * - 実際の送信・channel ごとのログ・再試行は SendBusinessNotification が行う。送信の失敗は業務処理を取り消さない
 * - 配信対象: 受講生・コーチで、状態が「受講中」のユーザーだけ。管理者・操作した本人は対象外
 */
class NotificationService
{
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
     * 面談リマインダーを、受講生と担当コーチのうち未送信の人へ送る。
     *
     * アプリ内通知を「送信済み」の記録として使う。ここで送信済みの人を除き、
     * キューで待っている間に届いた分は、ジョブの実行時にもう一度確かめて除く。
     *
     * @return int キューに積んだ件数
     */
    public function meetingReminder(Meeting $meeting, MeetingReminderWindow $window): int
    {
        $meeting->loadMissing(['student', 'coach', 'enrollment.certification']);

        $notification = new MeetingReminder($meeting, $window);

        return $this->dispatchEach(
            $notification,
            collect([$meeting->student, $meeting->coach])
                ->filter(fn (?User $user) => $user !== null && $this->isDeliverable($user))
                ->reject(fn (User $user) => $notification->alreadyDelivered($user)),
        );
    }

    /**
     * Google カレンダーの連携が切れたコーチに、再連携を促す。操作した人がいない配信(通信中に検知)。
     *
     * @return int キューに積んだ件数
     */
    public function googleCalendarReconnectRequired(User $coach): int
    {
        return $this->dispatchEach(
            new GoogleCalendarReconnectRequired,
            collect([$coach])->filter(fn (User $user) => $this->isDeliverable($user)),
        );
    }

    /**
     * 管理者お知らせを配信する。
     *
     * @param Collection<int, User> $recipients
     *
     * @return int キューに積んだ件数
     */
    public function announcementDispatched(Announcement $announcement, Collection $recipients, User $actor): int
    {
        return $this->deliver(new AdminAnnouncement($announcement), $recipients, $actor);
    }

    /**
     * @param Collection<int, User|null> $candidates
     *
     * @return int キューに積んだ件数
     */
    private function deliver(BusinessNotification $notification, Collection $candidates, User $actor): int
    {
        return $this->dispatchEach(
            $notification,
            $candidates->filter(fn (?User $user) => $user !== null && $this->isDeliverable($user, $actor)),
        );
    }

    /**
     * 宛先ごとに別の通知 ID(ULID)を振り、1 人 1 ジョブで積む。
     *
     * @param Collection<int, User> $recipients
     */
    private function dispatchEach(BusinessNotification $notification, Collection $recipients): int
    {
        $count = 0;

        foreach ($recipients->unique('id') as $recipient) {
            $perRecipient = clone $notification;
            $perRecipient->id = (string) Str::ulid();

            SendBusinessNotification::dispatch($perRecipient, $recipient);
            $count++;
        }

        return $count;
    }

    /** 操作した人がいない配信(定期実行)では $actor を渡さない。 */
    private function isDeliverable(User $user, ?User $actor = null): bool
    {
        return $user->id !== $actor?->id
            && in_array($user->role, [UserRole::Student, UserRole::Coach], true)
            && $user->status === UserStatus::InProgress;
    }
}
