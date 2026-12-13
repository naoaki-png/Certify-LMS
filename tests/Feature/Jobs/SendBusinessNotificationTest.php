<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Enums\MeetingReminderWindow;
use App\Jobs\SendBusinessNotification;
use App\Models\ChatMember;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\BusinessNotification;
use App\Notifications\MeetingReminder;
use App\Notifications\MeetingReserved;
use App\Services\Notification\NotificationService;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\ContentTestHelpers;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * 業務通知の送信ジョブ(キュー化・再試行・失敗ジョブ・二重配信防止)。
 */
class SendBusinessNotificationTest extends TestCase
{
    use ContentTestHelpers, NotificationTestHelpers, RefreshDatabase;

    // ---- キューへの積み方 ----

    public function test_each_recipient_gets_its_own_job_queued_after_commit(): void
    {
        Queue::fake();
        ['student' => $student, 'room' => $room] = $this->makeChatRoom();
        $otherCoach = User::factory()->coach()->inProgress()->create();
        ChatMember::factory()->create(['chat_room_id' => $room->id, 'user_id' => $otherCoach->id]);

        $this->actingAs($student)->post(route('chat.storeMessage', $room), ['body' => 'こんにちは'])
            ->assertSessionHasNoErrors();

        // 送信者以外の 2 人に、1 人 1 ジョブ。どのジョブもトランザクション確定後に積まれる設定
        Queue::assertPushed(SendBusinessNotification::class, 2);
        Queue::assertPushed(SendBusinessNotification::class, fn (SendBusinessNotification $job) => $job->afterCommit === true);
        $this->assertSame(0, DatabaseNotification::query()->count(), 'worker が処理するまでは何も送られない');
    }

    /**
     * 「確定後に積む」は database ドライバで効く(Laravel 10 の sync ドライバは、その場で実行する)。
     */
    public function test_job_is_queued_only_when_the_transaction_commits(): void
    {
        config(['queue.default' => 'database']);
        $coach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        try {
            DB::transaction(function () use ($meeting): void {
                app(NotificationService::class)->meetingReserved($meeting->fresh());

                throw new RuntimeException('業務処理の失敗');
            });
        } catch (RuntimeException) {
            // 期待どおり
        }
        $this->assertDatabaseCount('jobs', 0);

        DB::transaction(fn () => app(NotificationService::class)->meetingReserved($meeting->fresh()));
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(0, DatabaseNotification::query()->count(), 'worker が処理するまでは何も送られない');
    }

    // ---- 再試行と失敗ジョブ ----

    public function test_mail_failure_is_retried_after_backoff_and_retry_sends_only_the_mail(): void
    {
        [$job, $coach] = $this->reservedJob();
        $this->useFailingMailTransport();

        // 1 回目: アプリ内は作成、メールは失敗 → 10 秒後に再試行
        $job->setJob($this->queueJob(attempts: 1, expect: fn ($m) => $m->shouldReceive('release')->once()->with(10)));
        $job->handle();
        $this->assertSame(1, $coach->notifications()->count());

        // 2 回目: メールが直っていれば、メールだけを送る(アプリ内は作り直さない)
        $this->useWorkingMailTransport();
        $job->setJob($this->queueJob(attempts: 2));
        $job->handle();

        $this->assertSame(1, $coach->notifications()->count());
        $this->assertCount(1, $this->sentMails());
    }

    public function test_second_failure_waits_longer(): void
    {
        [$job] = $this->reservedJob();
        $this->useFailingMailTransport();

        $job->setJob($this->queueJob(attempts: 2, expect: fn ($m) => $m->shouldReceive('release')->once()->with(60)));

        $job->handle();
    }

    public function test_third_failure_waits_the_longest(): void
    {
        [$job] = $this->reservedJob();
        $this->useFailingMailTransport();

        $job->setJob($this->queueJob(attempts: 3, expect: fn ($m) => $m->shouldReceive('release')->once()->with(300)));

        $job->handle();
    }

    public function test_failure_on_the_last_attempt_is_recorded_as_a_failed_job(): void
    {
        [$job] = $this->reservedJob();
        $this->useFailingMailTransport();

        $job->setJob($this->queueJob(attempts: 4, expect: function ($m): void {
            $m->shouldReceive('fail')->once()->with(Mockery::type(TransportException::class));
            $m->shouldNotReceive('release');
        }));

        $job->handle();
    }

    /**
     * 本番と同じ database ドライバ + worker で、4 回失敗したら failed_jobs に残り、再投入できることを確かめる。
     */
    public function test_worker_retries_with_backoff_then_records_failed_job_that_can_be_retried(): void
    {
        config(['queue.default' => 'database']);
        $coach = User::factory()->coach()->inProgress()->create();
        $student = User::factory()->student()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();
        $this->useFailingMailTransport();

        app(NotificationService::class)->meetingReserved($meeting);

        $this->artisan('queue:work', ['--once' => true]);   // 1 回目: アプリ内は作成、メールは失敗
        $this->assertSame(1, $coach->notifications()->count());
        $this->artisan('queue:work', ['--once' => true]);   // まだ 10 秒たっていないので、何もしない
        $this->assertDatabaseCount('jobs', 1);

        $this->travel(11)->seconds();
        $this->artisan('queue:work', ['--once' => true]);   // 2 回目: 失敗 → 60 秒後に再試行
        $this->travel(61)->seconds();
        $this->artisan('queue:work', ['--once' => true]);   // 3 回目: 失敗 → 300 秒後に再試行
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->travel(301)->seconds();
        $this->artisan('queue:work', ['--once' => true]);   // 4 回目: 失敗 → 失敗ジョブとして記録

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertSame(1, $coach->notifications()->count(), '再試行でアプリ内通知は増えない');

        // メールが直ってから再投入すると、メールだけが届く
        $this->useWorkingMailTransport();
        $this->artisan('queue:retry', ['id' => ['all']]);
        $this->artisan('queue:work', ['--once' => true]);

        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, $coach->notifications()->count());
        $this->assertCount(1, $this->sentMails());
    }

    public function test_mail_is_not_sent_when_the_in_app_notification_could_not_be_created(): void
    {
        $recipient = User::factory()->coach()->inProgress()->create();
        $notification = new class extends BusinessNotification
        {
            public function notificationType(): string
            {
                return 'broken';
            }

            public function title(): string
            {
                return 't';
            }

            public function message(): string
            {
                return 'm';
            }

            public function mailSubject(): string
            {
                return 's';
            }

            public function target(User $notifiable): array
            {
                return ['notifications.index', []];
            }

            public function toArray(object $notifiable): array
            {
                throw new RuntimeException('DB に書けない');
            }
        };
        $notification->id = (string) Str::ulid();
        $job = new SendBusinessNotification($notification, $recipient);
        $job->setJob($this->queueJob(attempts: 1, expect: fn ($m) => $m->shouldReceive('release')->once()->with(10)));

        $job->handle();

        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }

    // ---- 面談リマインダーの二重配信防止 ----

    public function test_reminder_queued_twice_is_delivered_once(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create();

        // 前の実行のジョブがまだ処理されないうちに、次の実行が同じリマインダーを積んだ状態
        $first = $this->reminderJob($meeting, $student);
        $second = $this->reminderJob($meeting, $student);
        $first->handle();
        $second->handle();

        $this->assertSame(1, $student->notifications()->count());
        $this->assertCount(1, $this->sentMails());
    }

    public function test_reminder_retry_still_sends_its_own_mail(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create();
        $job = $this->reminderJob($meeting, $student);
        $this->useFailingMailTransport();
        $job->setJob($this->queueJob(attempts: 1, expect: fn ($m) => $m->shouldReceive('release')->once()));
        $job->handle();

        $this->useWorkingMailTransport();
        $job->setJob($this->queueJob(attempts: 2));
        $job->handle();

        $this->assertSame(1, $student->notifications()->count());
        $this->assertCount(1, $this->sentMails(), '自分のアプリ内通知を「別の配信」と見なして止めない');
    }

    // ---- 補助 ----

    /**
     * @return array{0: SendBusinessNotification, 1: User}
     */
    private function reservedJob(): array
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->create();
        $notification = new MeetingReserved($meeting);
        $notification->id = (string) Str::ulid();

        return [new SendBusinessNotification($notification, $coach), $coach];
    }

    private function reminderJob(Meeting $meeting, User $recipient): SendBusinessNotification
    {
        $notification = new MeetingReminder($meeting->fresh(['enrollment.certification']), MeetingReminderWindow::Eve);
        $notification->id = (string) Str::ulid();

        return new SendBusinessNotification($notification, $recipient);
    }

    /**
     * worker から渡される「キューの中のジョブ」の代わり。何回目の実行か(attempts)を決めて渡す。
     */
    private function queueJob(int $attempts, ?callable $expect = null): Job
    {
        $mock = Mockery::mock(Job::class);
        $mock->shouldReceive('attempts')->andReturn($attempts);
        if ($expect !== null) {
            $expect($mock);
        } else {
            $mock->shouldNotReceive('release');
            $mock->shouldNotReceive('fail');
        }

        return $mock;
    }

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

    private function useWorkingMailTransport(): void
    {
        config(['mail.default' => 'array']);
        app('mail.manager')->purge();
    }
}
