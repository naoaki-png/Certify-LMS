<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\Certification;
use App\Models\ChatMember;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\QaThread;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\ContentTestHelpers;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * 業務イベント(チャット投稿・回答投稿・面談予約・面談キャンセル)からの通知の発火。
 */
class DispatchTest extends TestCase
{
    use ContentTestHelpers, NotificationTestHelpers, RefreshDatabase;

    private function postChat(User $sender, $room, string $body = 'こんにちは'): void
    {
        $this->actingAs($sender)->post(route('chat.storeMessage', $room), ['body' => $body])->assertSessionHasNoErrors();
    }

    private function notificationsOf(User $user): Collection
    {
        return DatabaseNotification::query()->where('notifiable_id', $user->id)->get();
    }

    // ---- ① チャット ----

    public function test_student_message_notifies_coach_only_and_not_the_sender(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();

        $this->postChat($student, $room, 'ご相談があります');

        $this->assertCount(1, $this->notificationsOf($coach));
        $this->assertCount(0, $this->notificationsOf($student));
        $data = $this->notificationsOf($coach)->first()->data;
        $this->assertSame('chat_message_received', $data['notification_type']);
        $this->assertSame('chat.show', $data['route_name']);
        $this->assertSame(['room' => $room->id], $data['route_params']);
        $this->assertStringContainsString($student->name, $data['title']);
        $this->assertSame('ご相談があります', $data['message']);
    }

    public function test_coach_message_notifies_student(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();

        $this->postChat($coach, $room);

        $this->assertCount(1, $this->notificationsOf($student));
        $this->assertCount(0, $this->notificationsOf($coach));
    }

    public function test_every_other_room_member_is_notified_once(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room, 'certification' => $certification] = $this->makeChatRoom();
        $coach2 = User::factory()->coach()->inProgress()->create();
        $this->assignCoach($coach2, $certification);
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach2->id]);

        $this->postChat($student, $room);

        $this->assertCount(1, $this->notificationsOf($coach));
        $this->assertCount(1, $this->notificationsOf($coach2));
        $this->assertCount(2, $this->sentMails());
    }

    public function test_consecutive_messages_each_notify_without_merging(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();

        $this->postChat($student, $room, '1 通目');
        $this->postChat($student, $room, '2 通目');
        $this->postChat($student, $room, '3 通目');

        $this->assertCount(3, $this->notificationsOf($coach));
        $this->assertCount(3, $this->sentMails());
    }

    public function test_notification_ids_are_ulids_and_distinct(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();

        $this->postChat($student, $room);
        $this->postChat($student, $room);

        $ids = $this->notificationsOf($coach)->pluck('id');
        $this->assertCount(2, $ids->unique());
        $ids->each(fn ($id) => $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id));
    }

    // ---- ② 質問への回答 ----

    public function test_reply_notifies_thread_owner(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($owner)->create(['title' => '例題 2 について']);
        $coach = User::factory()->coach()->inProgress()->create();
        $this->assignCoach($coach, $thread->certification);

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), ['body' => 'こう考えます'])
            ->assertSessionHasNoErrors();

        $this->assertCount(1, $this->notificationsOf($owner));
        $data = $this->notificationsOf($owner)->first()->data;
        $this->assertSame('qa_reply_received', $data['notification_type']);
        $this->assertSame('qa-board.show', $data['route_name']);
        $this->assertSame(['thread' => $thread->id], $data['route_params']);
        $this->assertStringContainsString('例題 2 について', $data['title']);
        $this->assertCount(0, $this->notificationsOf($coach));
    }

    public function test_owner_replying_to_own_thread_does_not_notify(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($owner)->create();

        $this->actingAs($owner)->post(route('qa-board.replies.store', $thread), ['body' => '自己解決しました'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }

    public function test_posting_a_new_question_notifies_nobody(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($coach, $certification);

        $this->actingAs($student)->post(route('qa-board.store'), [
            'certification_id' => $certification->id,
            'title' => '質問です',
            'body' => '本文です',
        ]);

        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }

    // ---- ③④ 面談 ----

    private function reserve(User $student, User $coach, Certification $certification): Meeting
    {
        $this->assignCoach($coach, $certification);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談',
        ])->assertSessionHasNoErrors();

        return Meeting::query()->latest('created_at')->firstOrFail();
    }

    public function test_reservation_notifies_assigned_coach_with_meeting_list_target(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/a']);

        $this->reserve($student, $coach, Certification::factory()->published()->create());

        $this->assertCount(0, $this->notificationsOf($student));
        $this->assertCount(1, $this->notificationsOf($coach));
        $data = $this->notificationsOf($coach)->first()->data;
        $this->assertSame('meeting_reserved', $data['notification_type']);
        $this->assertSame('coach.meetings.index', $data['route_name']);
        $this->assertStringContainsString($student->name, $data['title']);
    }

    public function test_student_cancel_notifies_coach_and_coach_cancel_notifies_student(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->inProgress()->create();
        $byStudent = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create(['scheduled_at' => now()->addDays(3)->startOfHour()]);
        $byCoach = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create(['scheduled_at' => now()->addDays(4)->startOfHour()]);

        $this->actingAs($student)->post(route('meetings.cancel', $byStudent))->assertSessionHasNoErrors();
        $toCoach = $this->notificationsOf($coach);
        $this->assertCount(1, $toCoach);
        $this->assertCount(0, $this->notificationsOf($student));
        $this->assertSame('meeting_canceled', $toCoach->first()->data['notification_type']);
        $this->assertSame('coach.meetings.index', $toCoach->first()->data['route_name']);

        $this->actingAs($coach)->post(route('meetings.cancel', $byCoach))->assertSessionHasNoErrors();
        $toStudent = $this->notificationsOf($student);
        $this->assertCount(1, $toStudent);
        $this->assertCount(1, $this->notificationsOf($coach));
        $this->assertSame('meetings.index', $toStudent->first()->data['route_name']);
    }

    public function test_clicking_meeting_notification_goes_to_role_specific_list(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create(['scheduled_at' => now()->addDays(3)->startOfHour()]);

        $this->actingAs($coach)->post(route('meetings.cancel', $meeting));
        $notification = $this->notificationsOf($student)->first();

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('meetings.index'));
    }

    // ---- 配信対象の制御 ----

    /**
     * @return array<string, array{0: string}>
     */
    public static function notInProgress(): array
    {
        return ['invited' => ['invited'], 'graduated' => ['graduated'], 'withdrawn' => ['withdrawn']];
    }

    /**
     * @dataProvider notInProgress
     */
    public function test_recipient_who_is_not_in_progress_gets_neither_notification_nor_mail(string $state): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();
        $coach->update(['status' => $state]);

        $this->postChat($student, $room);

        $this->assertCount(0, $this->notificationsOf($coach));
        $this->assertCount(0, $this->sentMails());
    }

    /**
     * @dataProvider notInProgress
     */
    public function test_student_who_is_not_in_progress_gets_nothing_when_coach_cancels(string $state): void
    {
        $student = User::factory()->student()->{$state}()->create(['max_meetings' => 5]);
        $coach = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create(['scheduled_at' => now()->addDays(3)->startOfHour()]);

        $this->actingAs($coach)->post(route('meetings.cancel', $meeting));

        $this->assertCount(0, $this->notificationsOf($student));
        $this->assertCount(0, $this->sentMails());
    }

    public function test_admin_in_a_room_is_never_notified(): void
    {
        ['student' => $student, 'room' => $room] = $this->makeChatRoom();
        $admin = User::factory()->admin()->inProgress()->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $admin->id]);

        $this->postChat($student, $room);

        $this->assertCount(0, $this->notificationsOf($admin));
        $this->assertNotContains($admin->email, $this->sentMails()->map(fn ($m) => $this->mailRecipient($m))->all());
    }

    public function test_in_progress_recipients_are_notified(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();

        $this->postChat($student, $room);

        $this->assertCount(1, $this->notificationsOf($coach));
        $this->assertCount(1, $this->sentMails());
    }

    // ---- メール ----

    public function test_mail_goes_only_to_the_recipient_with_prefixed_subject_and_link(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();

        $this->postChat($student, $room, 'メール確認用');

        $mails = $this->sentMails();
        $this->assertCount(1, $mails);
        $mail = $mails->first();
        $this->assertSame($coach->email, $this->mailRecipient($mail));
        $this->assertStringStartsWith('【Certify LMS】', $mail->getSubject());
        $body = $mail->getTextBody().$mail->getHtmlBody();
        $this->assertStringContainsString('メール確認用', $body);
        $this->assertStringContainsString(route('chat.show', $room), $body);
    }

    public function test_mail_subject_per_type(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($owner)->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $this->assignCoach($coach, $thread->certification);

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), ['body' => '回答']);

        $this->assertSame('【Certify LMS】質問への回答がありました', $this->sentMails()->first()->getSubject());
    }

    // ---- 失敗時の扱い ----

    private function useFailingMailTransport(): void
    {
        Mail::extend('failing', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('SMTP down');
            }

            public function __toString(): string
            {
                return 'failing';
            }
        });
        config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
        app('mail.manager')->purge();
    }

    public function test_mail_failure_keeps_the_business_action_and_in_app_notification_and_logs_per_channel(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room] = $this->makeChatRoom();
        $this->useFailingMailTransport();
        Log::spy();

        $this->actingAs($student)->post(route('chat.storeMessage', $room), ['body' => 'メールは落ちる'])
            ->assertRedirect(route('chat.show', $room))
            ->assertSessionHasNoErrors();

        // 業務処理(投稿)もアプリ内通知も残る。
        $this->assertDatabaseHas('chat_messages', ['body' => 'メールは落ちる']);
        $this->assertCount(1, $this->notificationsOf($coach));

        // 結果は channel ごとに別のログで確認できる(database は成功、mail は失敗)。
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c) => $m === 'notification.sent' && $c['channel'] === 'database')->once();
        Log::shouldHaveReceived('error')->withArgs(fn ($m, $c) => $m === 'notification.failed' && $c['channel'] === 'mail')->once();
    }

    public function test_one_recipient_failure_does_not_stop_the_others(): void
    {
        ['student' => $student, 'coach' => $coach, 'room' => $room, 'certification' => $certification] = $this->makeChatRoom();
        $coach2 = User::factory()->coach()->inProgress()->create();
        $this->assignCoach($coach2, $certification);
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $coach2->id]);
        $this->useFailingMailTransport();

        $this->postChat($student, $room);

        $this->assertCount(1, $this->notificationsOf($coach));
        $this->assertCount(1, $this->notificationsOf($coach2));
    }

    // ---- 業務処理が失敗したときは通知しない ----

    public function test_failed_chat_post_notifies_nobody(): void
    {
        ['student' => $student, 'room' => $room] = $this->makeChatRoom();

        $this->actingAs($student)->post(route('chat.storeMessage', $room), ['body' => ''])
            ->assertSessionHasErrors('body');

        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }

    public function test_failed_reply_notifies_nobody(): void
    {
        $owner = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->byUser($owner)->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $this->assignCoach($coach, $thread->certification);

        $this->actingAs($coach)->post(route('qa-board.replies.store', $thread), ['body' => ''])
            ->assertSessionHasErrors('body');

        $this->assertSame(0, DatabaseNotification::query()->count());
    }

    public function test_failed_reservation_notifies_nobody(): void
    {
        // 面談回数が 0 の受講生は予約できず(トランザクションがロールバックされ)、通知も出ない。
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 0]);
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $this->assignCoach($coach, $certification);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);

        $this->actingAs($student)->post(route('meetings.store', $enrollment), [
            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '相談',
        ]);

        $this->assertSame(0, Meeting::query()->count());
        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }
}
