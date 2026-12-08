<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\UserStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * 面談リマインダー(前日 / 1 時間前)の定期実行コマンド。
 */
class SendMeetingRemindersCommandTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 18:00:00'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function makeMeeting(string $scheduledAt, array $attributes = [], ?User $student = null, ?User $coach = null): Meeting
    {
        $student ??= User::factory()->student()->inProgress()->create();
        $coach ??= User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create(['name' => '基本情報テスト資格']);
        $enrollment = Enrollment::factory()->for($student)->for($certification)->create();

        return Meeting::factory()->reserved()->forEnrollment($enrollment)->forCoach($coach)->create($attributes + [
            'scheduled_at' => Carbon::parse($scheduledAt),
            'topic' => "過去問の進め方\n2行目の相談",
            'meeting_url_snapshot' => 'https://meet.example.com/abc',
        ]);
    }

    private function runReminder(string $window): void
    {
        $this->artisan('notifications:send-meeting-reminders', ['--window' => $window])->assertExitCode(0);
    }

    private function notificationsOf(User $user): Collection
    {
        return DatabaseNotification::query()->where('notifiable_id', $user->id)->get();
    }

    // ---- 対象の時刻 ----

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function eveBoundaries(): array
    {
        return [
            '当日の最後' => ['2026-12-10 23:59:59', 0],
            '翌日 0:00' => ['2026-12-11 00:00:00', 2],
            '翌日 23:59' => ['2026-12-11 23:59:59', 2],
            '翌々日 0:00' => ['2026-12-12 00:00:00', 0],
        ];
    }

    #[DataProvider('eveBoundaries')]
    public function test_eve_targets_meetings_starting_tomorrow(string $scheduledAt, int $expected): void
    {
        $this->makeMeeting($scheduledAt);

        $this->runReminder('eve');

        $this->assertSame($expected, DatabaseNotification::query()->count());
        $this->assertCount($expected, $this->sentMails());
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function oneHourBoundaries(): array
    {
        return [
            '54 分後' => ['2026-12-10 18:54:00', 0],
            '55 分後' => ['2026-12-10 18:55:00', 2],
            '65 分後' => ['2026-12-10 19:05:00', 2],
            '66 分後' => ['2026-12-10 19:06:00', 0],
        ];
    }

    #[DataProvider('oneHourBoundaries')]
    public function test_one_hour_before_targets_meetings_starting_in_55_to_65_minutes(string $scheduledAt, int $expected): void
    {
        $this->makeMeeting($scheduledAt);

        $this->runReminder('one_hour_before');

        $this->assertSame($expected, DatabaseNotification::query()->count());
        $this->assertCount($expected, $this->sentMails());
    }

    public function test_seconds_of_the_execution_time_do_not_move_the_range(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 18:00:40'));
        $this->makeMeeting('2026-12-10 18:55:00');

        $this->runReminder('one_hour_before');

        $this->assertSame(2, DatabaseNotification::query()->count());
    }

    // ---- 対象の面談・受信者 ----

    public function test_canceled_and_completed_meetings_are_not_reminded(): void
    {
        $this->makeMeeting('2026-12-11 10:00:00', ['status' => 'canceled']);
        $this->makeMeeting('2026-12-11 11:00:00', ['status' => 'completed']);

        $this->runReminder('eve');

        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }

    /**
     * @return array<string, array{0: UserStatus}>
     */
    public static function inactiveStatuses(): array
    {
        return [
            '招待中' => [UserStatus::Invited],
            '卒業' => [UserStatus::Graduated],
            '退会済' => [UserStatus::Withdrawn],
        ];
    }

    #[DataProvider('inactiveStatuses')]
    public function test_recipient_status_is_judged_per_recipient(UserStatus $status): void
    {
        $meeting = $this->makeMeeting('2026-12-11 10:00:00');
        $meeting->student->forceFill(['status' => $status])->save();

        $this->runReminder('eve');

        $this->assertCount(0, $this->notificationsOf($meeting->student));
        $this->assertCount(1, $this->notificationsOf($meeting->coach));
        $this->assertCount(1, $this->sentMails());
    }

    public function test_soft_deleted_recipient_is_skipped(): void
    {
        $meeting = $this->makeMeeting('2026-12-11 10:00:00');
        $meeting->coach->delete();

        $this->runReminder('eve');

        $this->assertCount(1, $this->notificationsOf($meeting->student));
        $this->assertCount(1, $this->sentMails());
    }

    // ---- 通知とメールの内容 ----

    public function test_notification_links_to_meeting_detail_and_mail_has_the_details(): void
    {
        $meeting = $this->makeMeeting('2026-12-11 10:00:00');

        $this->runReminder('eve');

        foreach ([$meeting->student, $meeting->coach] as $user) {
            $data = $this->notificationsOf($user)->sole()->data;
            $this->assertSame('meeting_reminder', $data['notification_type']);
            $this->assertSame('meetings.show', $data['route_name']);
            $this->assertSame(['meeting' => $meeting->id], $data['route_params']);
            $this->assertSame($meeting->id, $data['meeting_id']);
            $this->assertSame('eve', $data['reminder_window']);
            $this->assertStringContainsString('2026/12/11 10:00', $data['message']);

            $this->actingAs($user)->get(route($data['route_name'], $data['route_params']))->assertOk();
        }

        $mail = $this->sentMails()->first();
        $this->assertStringStartsWith('【Certify LMS】', $mail->getSubject());
        $body = $mail->getHtmlBody();
        foreach (['2026/12/11 10:00', '基本情報テスト資格', '過去問の進め方<br />', '2行目の相談', 'https://meet.example.com/abc', route('meetings.show', $meeting)] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }
    }

    public function test_topic_is_escaped_in_the_mail(): void
    {
        $this->makeMeeting('2026-12-11 10:00:00', ['topic' => '<script>alert(1)</script>']);

        $this->runReminder('eve');

        $this->assertStringNotContainsString('<script>', $this->sentMails()->first()->getHtmlBody());
    }

    // ---- 重複防止 ----

    public function test_rerun_does_not_send_twice(): void
    {
        $this->makeMeeting('2026-12-11 10:00:00');

        $this->runReminder('eve');
        $this->runReminder('eve');

        $this->assertSame(2, DatabaseNotification::query()->count());
        $this->assertCount(2, $this->sentMails());
    }

    public function test_two_windows_are_sent_separately(): void
    {
        $meeting = $this->makeMeeting('2026-12-11 10:00:00');
        $this->runReminder('eve');

        $this->travelTo(Carbon::parse('2026-12-11 09:00:00'));
        $this->runReminder('one_hour_before');
        $this->travelTo(Carbon::parse('2026-12-11 09:05:00'));
        $this->runReminder('one_hour_before');

        $this->assertCount(2, $this->notificationsOf($meeting->student));
        $this->assertCount(4, $this->sentMails());
    }

    public function test_each_meeting_is_judged_separately(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->makeMeeting('2026-12-11 10:00:00', student: $student);
        $this->runReminder('eve');
        $this->makeMeeting('2026-12-11 11:00:00', student: $student);

        $this->runReminder('eve');

        $this->assertCount(2, $this->notificationsOf($student));
    }

    public function test_only_the_missing_recipient_is_sent_on_rerun(): void
    {
        $meeting = $this->makeMeeting('2026-12-11 10:00:00');
        $this->runReminder('eve');
        $this->notificationsOf($meeting->coach)->sole()->delete();

        $this->runReminder('eve');

        $this->assertCount(1, $this->notificationsOf($meeting->student));
        $this->assertCount(1, $this->notificationsOf($meeting->coach));
        $this->assertCount(3, $this->sentMails());
    }

    public function test_meeting_being_processed_by_another_run_is_skipped(): void
    {
        $meeting = $this->makeMeeting('2026-12-11 10:00:00');
        Cache::lock("meeting-reminder:eve:{$meeting->id}", 60)->get();

        $this->runReminder('eve');

        $this->assertSame(0, DatabaseNotification::query()->count());
        $this->assertCount(0, $this->sentMails());
    }

    public function test_mail_failure_keeps_in_app_notification_and_continues(): void
    {
        $this->makeMeeting('2026-12-11 10:00:00');
        $this->makeMeeting('2026-12-11 11:00:00');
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

        $this->runReminder('eve');

        $this->assertSame(4, DatabaseNotification::query()->count());
    }

    public function test_more_than_one_chunk_is_processed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $base = Carbon::parse('2026-12-11 00:00:00');
        $first = $this->makeMeeting($base->toDateTimeString(), student: $student, coach: $coach);
        foreach (range(1, 100) as $i) {
            Meeting::factory()->reserved()->forEnrollment($first->enrollment)->forCoach($coach)
                ->create(['scheduled_at' => $base->copy()->addMinutes($i)]);
        }

        $this->runReminder('eve');

        $this->assertCount(101, $this->notificationsOf($coach));
    }

    // ---- コマンドの引数・定期実行 ----

    public function test_unknown_or_missing_window_fails_without_sending(): void
    {
        $this->makeMeeting('2026-12-11 10:00:00');

        $this->artisan('notifications:send-meeting-reminders', ['--window' => 'tomorrow'])->assertExitCode(2);
        $this->artisan('notifications:send-meeting-reminders')->assertExitCode(2);

        $this->assertSame(0, DatabaseNotification::query()->count());
    }

    public function test_both_windows_are_scheduled_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'notifications:send-meeting-reminders'));

        $this->assertCount(2, $events);
        $eve = $events->first(fn (Event $event) => str_contains($event->command, '--window=eve'));
        $oneHour = $events->first(fn (Event $event) => str_contains($event->command, '--window=one_hour_before'));
        $this->assertSame('0 18 * * *', $eve->expression);
        $this->assertSame('*/5 * * * *', $oneHour->expression);
        $this->assertTrue($eve->withoutOverlapping);
        $this->assertTrue($oneHour->withoutOverlapping);
    }
}
