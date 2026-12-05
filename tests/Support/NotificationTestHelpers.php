<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\ChatRoom;
use App\Models\Enrollment;
use App\Models\User;
use App\Notifications\ChatMessageReceived;
use Carbon\Carbon;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;

/**
 * 通知まわりのテストで共通に使う準備・確認用ヘルパー。
 */
trait NotificationTestHelpers
{
    /**
     * 一覧・既読化のテスト用に、通知を 1 件 DB へ直接入れる。
     *
     * @param array<string, mixed> $data
     */
    protected function makeNotification(User $user, array $data = [], bool $read = false, ?Carbon $createdAt = null): DatabaseNotification
    {
        $createdAt ??= now();

        $notification = new DatabaseNotification;
        $notification->forceFill([
            'id' => (string) Str::ulid(),
            'type' => ChatMessageReceived::class,
            'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id,
            'data' => $data + [
                'notification_type' => 'chat_message_received',
                'title' => 'テスト通知',
                'message' => 'テスト本文',
                'route_name' => 'notifications.index',
                'route_params' => [],
            ],
            'read_at' => $read ? $createdAt->copy()->addMinute() : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ])->save();

        return $notification;
    }

    /**
     * 受講生 + 担当コーチが ChatMember のチャットルームを作る。
     *
     * @return array{student: User, coach: User, room: ChatRoom, certification: Certification}
     */
    protected function makeChatRoom(): array
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($coach, $certification);

        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();
        $room = ChatRoom::factory()->for($enrollment)->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $student->id]);
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach->id]);

        return compact('student', 'coach', 'room', 'certification');
    }

    /**
     * array ドライバで「送信されたメール」を取り出す(宛先・件名・本文の確認用)。
     *
     * @return Collection<int, Email>
     */
    protected function sentMails(): Collection
    {
        return collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage());
    }

    /**
     * メール 1 通の宛先アドレス。
     */
    protected function mailRecipient(Email $mail): string
    {
        return $mail->getTo()[0]->getAddress();
    }
}
