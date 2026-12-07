<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Models\Announcement;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * お知らせの配信(配信先・入力検証・失敗・二重送信)。
 */
class DispatchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    /**
     * @param array<string, mixed> $override
     */
    private function dispatchAnnouncement(array $override = [])
    {
        return $this->actingAs($this->admin)->post(route('admin.announcements.store'), $override + [
            'title' => 'メンテナンスのお知らせ',
            'body' => "1行目\n2行目 <b>タグ</b>",
            'target_type' => 'all_students',
        ]);
    }

    private function student(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    /**
     * @return array<int, SentMessage>
     */
    private function sentMails(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->all();
    }

    private function assertReceived(User $user, int $count): void
    {
        $this->assertSame($count, $user->notifications()->count(), $user->name);
    }

    public function test_all_students_reaches_only_in_progress_students(): void
    {
        $target = $this->student();
        $others = [
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->withdrawn()->create(),
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
        ];

        $this->dispatchAnnouncement()
            ->assertRedirect(route('admin.announcements.show', Announcement::sole()))
            ->assertSessionHas('success');

        $this->assertReceived($target, 1);
        foreach ($others as $user) {
            $this->assertReceived($user, 0);
        }

        $announcement = Announcement::sole();
        $this->assertSame(1, $announcement->dispatched_count);
        $this->assertSame($this->admin->id, $announcement->created_by_user_id);
        $this->assertNotNull($announcement->dispatched_at);

        $data = $target->notifications()->first()->data;
        $this->assertSame('admin_announcement', $data['notification_type']);
        $this->assertSame("1行目\n2行目 <b>タグ</b>", $data['body']);

        $this->assertCount(1, $this->sentMails());
        $mail = $this->sentMails()[0]->getOriginalMessage();
        $this->assertSame('【Certify LMS】メンテナンスのお知らせ', $mail->getSubject());
        $html = $mail->getHtmlBody();
        $this->assertStringContainsString('2行目 &lt;b&gt;タグ&lt;/b&gt;', $html);
        $this->assertStringContainsString(route('notifications.show', $target->notifications()->first()->id), $html);
    }

    public function test_certification_target_is_learning_in_progress_students_only(): void
    {
        $certification = Certification::factory()->published()->create();
        $learning = $this->student();
        $passed = $this->student();
        $failed = $this->student();
        $unrelated = $this->student();
        $graduated = User::factory()->student()->graduated()->create();
        Enrollment::factory()->for($learning)->for($certification)->learning()->create();
        Enrollment::factory()->for($passed)->for($certification)->passed()->create();
        Enrollment::factory()->for($failed)->for($certification)->failed()->create();
        Enrollment::factory()->for($graduated)->for($certification)->learning()->create();

        $this->dispatchAnnouncement(['target_type' => 'certification', 'target_certification_id' => $certification->id])
            ->assertSessionHas('success');

        $this->assertReceived($learning, 1);
        foreach ([$passed, $failed, $unrelated, $graduated] as $user) {
            $this->assertReceived($user, 0);
        }
        $this->assertSame(1, Announcement::sole()->dispatched_count);
    }

    public function test_user_target_reaches_only_that_student(): void
    {
        $target = $this->student();
        $other = $this->student();

        $this->dispatchAnnouncement(['target_type' => 'user', 'target_user_id' => $target->id])->assertSessionHas('success');

        $this->assertReceived($target, 1);
        $this->assertReceived($other, 0);
    }

    public function test_user_target_must_be_an_in_progress_student(): void
    {
        $invalid = [
            User::factory()->student()->graduated()->create(),
            User::factory()->student()->withdrawn()->create(),
            User::factory()->student()->invited()->create(),
            User::factory()->coach()->create(),
            $this->admin,
        ];

        foreach ($invalid as $user) {
            $this->dispatchAnnouncement(['target_type' => 'user', 'target_user_id' => $user->id])
                ->assertSessionHasErrors('target_user_id');
        }

        $this->assertDatabaseCount('announcements', 0);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?string}>
     */
    public static function inputs(): array
    {
        return [
            'タイトル未入力' => [['title' => ''], 'title'],
            'タイトル200文字' => [['title' => str_repeat('あ', 200)], null],
            'タイトル201文字' => [['title' => str_repeat('あ', 201)], 'title'],
            '本文未入力' => [['body' => ''], 'body'],
            '本文5000文字' => [['body' => str_repeat('あ', 5000)], null],
            '本文5001文字' => [['body' => str_repeat('あ', 5001)], 'body'],
            '種類が不正' => [['target_type' => 'coach'], 'target_type'],
            '資格指定で未選択' => [['target_type' => 'certification'], 'target_certification_id'],
            'ユーザー指定で未選択' => [['target_type' => 'user'], 'target_user_id'],
            '全受講生で資格に値' => [['target_certification_id' => 'x'], 'target_certification_id'],
            '全受講生でユーザーに値' => [['target_user_id' => 'x'], 'target_user_id'],
            '資格指定でユーザーに値' => [['target_type' => 'certification', 'target_user_id' => 'x'], 'target_user_id'],
            'ユーザー指定で資格に値' => [['target_type' => 'user', 'target_certification_id' => 'x'], 'target_certification_id'],
            '存在しない資格' => [['target_type' => 'certification', 'target_certification_id' => 'unknown'], 'target_certification_id'],
            '存在しないユーザー' => [['target_type' => 'user', 'target_user_id' => 'unknown'], 'target_user_id'],
        ];
    }

    /**
     * @dataProvider inputs
     *
     * @param array<string, mixed> $input
     */
    public function test_input_validation(array $input, ?string $errorKey): void
    {
        $response = $this->dispatchAnnouncement($input);

        $errorKey === null
            ? $response->assertSessionHasNoErrors()
            : $response->assertSessionHasErrors($errorKey);
        $this->assertDatabaseCount('announcements', $errorKey === null ? 1 : 0);
    }

    public function test_zero_recipients_still_leaves_history(): void
    {
        $certification = Certification::factory()->published()->create();

        $this->dispatchAnnouncement(['target_type' => 'certification', 'target_certification_id' => $certification->id])
            ->assertSessionHas('success');

        $this->assertSame(0, Announcement::sole()->dispatched_count);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertCount(0, $this->sentMails());
    }

    public function test_mail_failure_keeps_history_and_notifications(): void
    {
        $first = $this->student();
        $second = $this->student();
        Event::listen(MessageSending::class, function (): void {
            throw new \RuntimeException('mail down');
        });

        $this->dispatchAnnouncement()->assertSessionHas('success');

        $this->assertReceived($first, 1);
        $this->assertReceived($second, 1);
        $this->assertSame(2, Announcement::sole()->dispatched_count);
    }

    public function test_same_content_sent_twice_in_a_row_is_dispatched_once(): void
    {
        $student = $this->student();

        $this->dispatchAnnouncement();
        $this->dispatchAnnouncement()
            ->assertRedirect(route('admin.announcements.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('announcements', 1);
        $this->assertReceived($student, 1);

        $this->dispatchAnnouncement(['title' => '別のお知らせ'])->assertSessionHas('success');
        $this->travel(2)->minutes();
        $this->dispatchAnnouncement()->assertSessionHas('success');
        $this->assertDatabaseCount('announcements', 3);
    }

    public function test_history_does_not_change_when_the_recipient_changes(): void
    {
        $student = $this->student();
        $this->dispatchAnnouncement();

        $student->update(['status' => 'withdrawn']);
        $student->delete();

        $this->assertSame(1, Announcement::sole()->dispatched_count);
    }
}
