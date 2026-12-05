<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\ChatRoom;
use App\Models\QaThread;
use App\Models\User;
use App\Notifications\ChatMessageReceived;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

/**
 * 通知の動作確認用データ。固定の受講生・コーチに、4 種別・既読/未読を混ぜて 25 件ずつ入れる
 * (20 件/ページのページネーションと、未読のみタブの絞り込みを確認できる件数)。
 * 管理者には入れない(0 件の一覧を確認するため)。
 *
 * 遷移先は実在するチャットルーム・質問スレッドがあればそれを使う(行を押して画面遷移を確認できる)。
 * 無ければ、遷移先なし(押すと一覧へ戻る)の通知になる。
 */
class NotificationSeeder extends Seeder
{
    private const COUNT_PER_USER = 25;

    public function run(): void
    {
        $emails = ['student@certify-lms.test', 'coach@certify-lms.test', 'coach2@certify-lms.test'];

        foreach (User::query()->whereIn('email', $emails)->get() as $user) {
            $this->seedFor($user);
        }
    }

    private function seedFor(User $user): void
    {
        if ($user->notifications()->exists()) {
            return;
        }

        $roomId = ChatRoom::query()->value('id');
        $threadId = QaThread::query()->value('id');
        $isCoach = $user->role === UserRole::Coach;
        $meetingsRoute = $isCoach ? 'coach.meetings.index' : 'meetings.index';

        $templates = [
            ['chat_message_received', '新着メッセージがあります', '次回の面談までに、第 3 章の復習をしておきます。', $roomId ? ['chat.show', ['room' => $roomId]] : [null, []]],
            ['qa_reply_received', '質問に回答がありました', '例題 2 の考え方は、まず条件を整理するとわかりやすいです。', $threadId ? ['qa-board.show', ['thread' => $threadId]] : [null, []]],
            ['meeting_reserved', $isCoach ? '受講生が面談を予約しました' : '面談を予約しました', '日時: 2026/12/20 19:00', [$meetingsRoute, []]],
            ['meeting_canceled', '面談がキャンセルされました', '日時: 2026/12/21 20:00', [$meetingsRoute, []]],
        ];

        for ($i = 0; $i < self::COUNT_PER_USER; $i++) {
            [$type, $title, $message, [$route, $params]] = $templates[$i % count($templates)];
            $createdAt = now()->subHours(self::COUNT_PER_USER - $i);

            $notification = new DatabaseNotification;
            $notification->forceFill([
                'id' => (string) Str::ulid(),
                'type' => ChatMessageReceived::class,
                'notifiable_type' => $user->getMorphClass(),
                'notifiable_id' => $user->id,
                'data' => [
                    'notification_type' => $type,
                    'title' => $title,
                    'message' => $message,
                    'route_name' => $route,
                    'route_params' => $params,
                ],
                // 3 件に 1 件を既読にして、既読・未読を混在させる。
                'read_at' => $i % 3 === 0 ? $createdAt->copy()->addMinutes(10) : null,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();
        }
    }
}
