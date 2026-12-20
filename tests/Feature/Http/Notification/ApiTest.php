<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Http\Middleware\VerifyCsrfToken;
use App\Models\QaThread;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

/**
 * 通知の JSON API(ベルのポップオーバー用)と、Sanctum の Cookie 認証・CSRF 対策(S-A-05)。
 */
class ApiTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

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
    public function test_index_returns_only_own_notifications(string $role): void
    {
        $me = User::factory()->{$role}()->inProgress()->create();
        $other = User::factory()->{$role}()->inProgress()->create();
        $mine = $this->makeNotification($me);
        $this->makeNotification($me, read: true, createdAt: now()->subDay());
        $this->makeNotification($other);

        $this->actingAs($me)->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('meta', ['unread_count' => 1]);
    }

    public function test_index_returns_what_the_popover_row_needs(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $thread = QaThread::factory()->create();
        $notification = $this->makeNotification($student, [
            'title' => '質問に回答がありました',
            'message' => '回答の本文',
            'route_name' => 'qa-board.show',
            'route_params' => ['thread' => $thread->id],
        ], createdAt: now()->subMinutes(3));

        $this->actingAs($student)->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertExactJson([
                'data' => [[
                    'id' => $notification->id,
                    'title' => '質問に回答がありました',
                    'message' => '回答の本文',
                    'is_unread' => true,
                    'created_at' => $notification->fresh()->created_at->toIso8601String(),
                    'created_at_label' => $notification->fresh()->created_at->diffForHumans(),
                    'url' => route('qa-board.show', $thread),
                ]],
                'meta' => ['unread_count' => 1],
            ]);
    }

    public function test_index_returns_latest_20_newest_first(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notifications = collect(range(1, 21))
            ->map(fn (int $i) => $this->makeNotification($student, createdAt: now()->subMinutes($i)));

        $response = $this->actingAs($student)->getJson(route('api.v1.notifications.index'))->assertOk();

        $this->assertSame($notifications->take(20)->pluck('id')->all(), $response->json('data.*.id'));
        // 21 件目も未読件数には入る。
        $this->assertSame(21, $response->json('meta.unread_count'));
    }

    public function test_unread_tab_returns_only_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $unread = $this->makeNotification($student);
        $this->makeNotification($student, read: true);

        $response = $this->actingAs($student)->getJson(route('api.v1.notifications.index', ['tab' => 'unread']))->assertOk();

        $this->assertSame([$unread->id], $response->json('data.*.id'));
    }

    public function test_unknown_tab_is_rejected(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)->getJson(route('api.v1.notifications.index', ['tab' => 'read']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tab');
    }

    public function test_admin_gets_empty_list_not_403(): void
    {
        $this->makeNotification(User::factory()->student()->create());

        $this->actingAs(User::factory()->admin()->create())
            ->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['unread_count' => 0]]);
    }

    public function test_graduated_student_can_use_api(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $this->makeNotification($student);

        $this->actingAs($student)->getJson(route('api.v1.notifications.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_mark_as_read_returns_target_url_and_remaining_unread_count(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['route_name' => 'meetings.index']);
        $this->makeNotification($student);

        $this->actingAs($student)->postJson(route('api.v1.notifications.markAsRead', $notification))
            ->assertOk()
            ->assertJsonPath('data.is_unread', false)
            ->assertJsonPath('data.url', route('meetings.index'))
            ->assertJsonPath('meta.unread_count', 1);

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_notification_without_target_points_to_the_list(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student, ['route_name' => 'no.such.route']);

        $this->actingAs($student)->postJson(route('api.v1.notifications.markAsRead', $notification))
            ->assertOk()
            ->assertJsonPath('data.url', route('notifications.index'));
    }

    public function test_mark_as_read_rejects_someone_elses_notification(): void
    {
        $notification = $this->makeNotification(User::factory()->student()->create());

        $this->actingAs(User::factory()->student()->inProgress()->create())
            ->postJson(route('api.v1.notifications.markAsRead', $notification))
            ->assertForbidden();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_mark_as_read_returns_404_for_unknown_id(): void
    {
        $this->actingAs(User::factory()->student()->inProgress()->create())
            ->postJson('/api/v1/notifications/does-not-exist/read')
            ->assertNotFound();
    }

    public function test_mark_all_marks_only_mine(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach (range(1, 25) as $i) {
            $this->makeNotification($student, createdAt: now()->subMinutes($i));
        }
        $others = $this->makeNotification(User::factory()->student()->create());

        $this->actingAs($student)->postJson(route('api.v1.notifications.markAllAsRead'))
            ->assertOk()
            ->assertExactJson(['meta' => ['unread_count' => 0]]);

        $this->assertSame(0, $student->unreadNotifications()->count());
        $this->assertNull($others->fresh()->read_at);
    }

    public function test_guest_gets_401_on_every_route(): void
    {
        $notification = $this->makeNotification(User::factory()->student()->create());

        $this->getJson(route('api.v1.notifications.index'))->assertUnauthorized();
        $this->postJson(route('api.v1.notifications.markAsRead', $notification))->assertUnauthorized();
        $this->postJson(route('api.v1.notifications.markAllAsRead'))->assertUnauthorized();
        // Accept ヘッダーが無くても、ログイン画面へのリダイレクトではなく 401 を返す。
        $this->get(route('api.v1.notifications.index'))->assertUnauthorized();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_csrf_cookie_route_issues_xsrf_token(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
    }

    public function test_write_from_frontend_requires_csrf_token(): void
    {
        $this->enableCsrfCheck();
        $student = User::factory()->student()->inProgress()->create();
        $notification = $this->makeNotification($student);
        $this->actingAs($student)->withSession(['_token' => 'correct-token'])->withHeader('Origin', config('app.url'));

        // トークン無し・違うトークンは 419 で、既読にならない。
        $this->postJson(route('api.v1.notifications.markAsRead', $notification))->assertStatus(419);
        $this->postJson(route('api.v1.notifications.markAllAsRead'), [], ['X-CSRF-TOKEN' => 'wrong'])->assertStatus(419);
        $this->assertNull($notification->fresh()->read_at);

        $this->postJson(route('api.v1.notifications.markAsRead', $notification), [], ['X-CSRF-TOKEN' => 'correct-token'])
            ->assertOk();
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_changing_password_after_using_api_keeps_me_logged_in(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->actingAs($student)->withHeader('Origin', config('app.url'));
        $this->getJson(route('api.v1.notifications.index'))->assertOk();

        $this->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();

        $this->getJson(route('api.v1.notifications.index'))->assertOk();
        $this->assertAuthenticatedAs($student);
    }

    /**
     * @dataProvider roles
     */
    public function test_topbar_has_popover_for_student_and_coach(string $role): void
    {
        $this->actingAs(User::factory()->{$role}()->inProgress()->create())
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('data-notification-popover-root', false)
            ->assertSee('data-notification-popover-panel', false);
    }

    public function test_topbar_has_no_popover_for_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertDontSee('data-notification-popover', false);
    }

    /**
     * Laravel はテスト実行中の CSRF 検証を省略するため、省略しない版に差し替える。
     */
    private function enableCsrfCheck(): void
    {
        $this->app->bind(VerifyCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }
}
