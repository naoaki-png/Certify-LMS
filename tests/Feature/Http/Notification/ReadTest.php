<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class ReadTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    public function test_clicking_unread_marks_as_read_and_goes_to_target(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $notification = $this->makeNotification($student, [
            'notification_type' => 'qa_reply_received',
            'route_name' => 'qa-board.show',
            'route_params' => ['thread' => $thread->id],
        ]);

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('qa-board.show', $thread));

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_coach_clicking_unread_marks_as_read_and_goes_to_target(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $notification = $this->makeNotification($coach, [
            'notification_type' => 'meeting_reserved',
            'route_name' => 'coach.meetings.index',
            'route_params' => [],
        ]);

        $this->actingAs($coach)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('coach.meetings.index'));

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_clicking_already_read_keeps_it_read_and_keeps_read_at(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['route_name' => 'meetings.index'], read: true, createdAt: now()->subDay());
        $readAt = $notification->fresh()->read_at;

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('meetings.index'));

        $this->assertTrue($notification->fresh()->read_at->equalTo($readAt));
    }

    public function test_missing_route_goes_back_to_the_list(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['route_name' => 'no.such.route']);

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.index'));

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_route_params_that_cannot_build_url_go_back_to_the_list(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['route_name' => 'qa-board.show', 'route_params' => []]);

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.index'));
    }

    public function test_deleted_target_keeps_the_notification_and_target_screen_decides(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create(['title' => '発火時点のタイトル']);
        $notification = $this->makeNotification($student, [
            'title' => '質問「発火時点のタイトル」に回答がありました',
            'route_name' => 'qa-board.show',
            'route_params' => ['thread' => $thread->id],
        ]);
        $thread->delete();

        // 通知は押せて(既読になり)、遷移先の画面は通常どおり 404 を返す。
        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('qa-board.show', $thread->id));
        $this->actingAs($student)->get(route('qa-board.show', $thread->id))->assertNotFound();

        // 一覧の表示は発火時点のまま。
        $this->actingAs($student)->get(route('notifications.index'))
            ->assertSee('質問「発火時点のタイトル」に回答がありました');
    }

    public function test_mark_all_marks_every_unread_of_mine_across_pages_and_tabs(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        foreach (range(1, 25) as $i) {
            $this->makeNotification($student, createdAt: now()->subMinutes($i));
        }
        $othersNotification = $this->makeNotification($other);

        // 2 ページ目・未読のみタブから押しても、自分宛の未読がすべて既読になる。
        $this->actingAs($student)->from(route('notifications.index', ['tab' => 'unread', 'page' => 2]))
            ->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'));

        $this->assertSame(0, $student->unreadNotifications()->count());
        $this->assertSame(25, $student->notifications()->whereNotNull('read_at')->count());
        $this->assertNull($othersNotification->fresh()->read_at);
    }

    public function test_show_displays_own_notification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['title' => '詳細タイトル', 'message' => '詳細本文']);

        $this->actingAs($student)->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertSee('詳細タイトル')
            ->assertSee('詳細本文');
    }
}
