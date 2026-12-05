<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    public function test_guest_is_redirected_to_login_on_every_route(): void
    {
        $notification = $this->makeNotification(User::factory()->student()->create());

        $this->get(route('notifications.index'))->assertRedirect(route('login'));
        $this->get(route('notifications.show', $notification))->assertRedirect(route('login'));
        $this->post(route('notifications.markAsRead', $notification))->assertRedirect(route('login'));
        $this->post(route('notifications.markAllAsRead'))->assertRedirect(route('login'));
        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_admin_gets_empty_list_not_403(): void
    {
        $admin = User::factory()->admin()->create();
        $this->makeNotification(User::factory()->student()->create());

        $response = $this->actingAs($admin)->get(route('notifications.index'));

        $response->assertOk();
        $this->assertCount(0, $response->viewData('notifications'));
        $this->assertSame(0, $response->viewData('unreadCount'));
        $response->assertSee('通知はありません');
    }

    public function test_admin_mark_all_as_read_returns_to_list_without_error(): void
    {
        $admin = User::factory()->admin()->create();
        $other = $this->makeNotification(User::factory()->student()->create());

        $this->actingAs($admin)->post(route('notifications.markAllAsRead'))
            ->assertRedirect(route('notifications.index'))
            ->assertSessionHasNoErrors();

        $this->assertNull($other->fresh()->read_at);
    }

    public function test_admin_cannot_mark_someone_elses_notification_as_read(): void
    {
        $admin = User::factory()->admin()->create();
        $notification = $this->makeNotification(User::factory()->student()->create());

        $this->actingAs($admin)->post(route('notifications.markAsRead', $notification))->assertForbidden();
        $this->assertNull($notification->fresh()->read_at);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function roles(): array
    {
        return ['student' => ['student'], 'coach' => ['coach']];
    }

    /**
     * @dataProvider roles
     */
    public function test_cannot_read_or_view_someone_elses_notification(string $role): void
    {
        $me = User::factory()->{$role}()->inProgress()->create();
        $someoneElse = User::factory()->{$role}()->inProgress()->create();
        $notification = $this->makeNotification($someoneElse);

        $this->actingAs($me)->post(route('notifications.markAsRead', $notification))->assertForbidden();
        $this->actingAs($me)->get(route('notifications.show', $notification))->assertForbidden();
        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_unknown_notification_id_returns_404(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)->post('/notifications/does-not-exist/read')->assertNotFound();
        $this->actingAs($student)->get('/notifications/does-not-exist')->assertNotFound();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function inactiveStatuses(): array
    {
        return ['graduated' => ['graduated'], 'withdrawn' => ['withdrawn'], 'invited' => ['invited']];
    }

    /**
     * @dataProvider inactiveStatuses
     */
    public function test_user_who_is_not_learning_can_still_open_own_list(string $state): void
    {
        $user = User::factory()->student()->{$state}()->create();
        $this->makeNotification($user, ['title' => '残っている通知']);

        $this->actingAs($user)->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('残っている通知');
    }
}
