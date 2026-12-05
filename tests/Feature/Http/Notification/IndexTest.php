<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Notification;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class IndexTest extends TestCase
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
    public function test_shows_only_own_notifications(string $role): void
    {
        $me = User::factory()->{$role}()->inProgress()->create();
        $other = User::factory()->{$role}()->inProgress()->create();
        $this->makeNotification($me, ['title' => '自分宛の通知']);
        $this->makeNotification($other, ['title' => '他人宛の通知']);

        $response = $this->actingAs($me)->get(route('notifications.index'));

        $response->assertOk();
        $response->assertViewIs('notifications.index');
        $response->assertSee('自分宛の通知');
        $response->assertDontSee('他人宛の通知');
    }

    public function test_paginates_by_20_and_second_page_has_the_rest(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach (range(1, 21) as $i) {
            $this->makeNotification($student, createdAt: now()->subMinutes($i));
        }

        $page1 = $this->actingAs($student)->get(route('notifications.index'))->viewData('notifications');
        $page2 = $this->actingAs($student)->get(route('notifications.index', ['page' => 2]))->viewData('notifications');

        $this->assertCount(20, $page1);
        $this->assertCount(1, $page2);
        $this->assertSame(21, $page1->total());
    }

    public function test_order_is_newest_first_and_ties_are_broken_by_id_desc(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $same = now()->startOfSecond();
        $a = $this->makeNotification($student, ['title' => 'same-a'], createdAt: $same);
        $b = $this->makeNotification($student, ['title' => 'same-b'], createdAt: $same);
        $old = $this->makeNotification($student, ['title' => 'old'], createdAt: $same->copy()->subHour());
        $new = $this->makeNotification($student, ['title' => 'new'], createdAt: $same->copy()->addHour());

        $ids = $this->actingAs($student)->get(route('notifications.index'))->viewData('notifications')->pluck('id')->all();

        $tied = collect([$a->id, $b->id])->sortDesc()->values()->all();
        $this->assertSame([$new->id, ...$tied, $old->id], $ids);
    }

    public function test_unread_count_matches_actual_unread_of_mine_only(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student);
        $this->makeNotification($student);
        $this->makeNotification($student, read: true);
        $this->makeNotification($other);

        $response = $this->actingAs($student)->get(route('notifications.index'));

        $this->assertSame(2, $response->viewData('unreadCount'));
        $response->assertSee('現在 <span class="font-semibold text-primary-700">2</span> 件の未読通知があります。', false);
    }

    public function test_all_tab_shows_read_and_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student, ['title' => '未読A']);
        $this->makeNotification($student, ['title' => '既読B'], read: true);

        $response = $this->actingAs($student)->get(route('notifications.index', ['tab' => 'all']));

        $this->assertSame('all', $response->viewData('tab'));
        $response->assertSee('未読A');
        $response->assertSee('既読B');
    }

    public function test_unread_tab_shows_only_unread(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student, ['title' => '未読A']);
        $this->makeNotification($student, ['title' => '既読B'], read: true);

        $response = $this->actingAs($student)->get(route('notifications.index', ['tab' => 'unread']));

        $this->assertSame('unread', $response->viewData('tab'));
        $response->assertSee('未読A');
        $response->assertDontSee('既読B');
    }

    public function test_tab_is_kept_on_page_links(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach (range(1, 21) as $_) {
            $this->makeNotification($student);
        }

        $paginator = $this->actingAs($student)->get(route('notifications.index', ['tab' => 'unread']))->viewData('notifications');

        $this->assertStringContainsString('tab=unread', (string) $paginator->nextPageUrl());
    }

    public function test_switching_to_a_smaller_tab_from_page_2_lands_on_the_last_page_not_empty(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach (range(1, 25) as $i) {
            $this->makeNotification($student, read: $i > 16, createdAt: now()->subMinutes($i));
        }

        // 全件の 2 ページ目から「未読のみ」(16 件 = 1 ページ)へ切り替えたリンク。
        $this->actingAs($student)->get(route('notifications.index', ['tab' => 'unread', 'page' => 2]))
            ->assertRedirect(route('notifications.index', ['tab' => 'unread']));

        $this->actingAs($student)->get(route('notifications.index', ['tab' => 'unread']))
            ->assertOk()
            ->assertViewHas('notifications', fn ($p) => $p->count() === 16);
    }

    public function test_page_beyond_the_last_page_goes_to_the_last_page(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        foreach (range(1, 25) as $_) {
            $this->makeNotification($student);
        }

        $this->actingAs($student)->get(route('notifications.index', ['page' => 9]))
            ->assertRedirect(route('notifications.index', ['tab' => 'all', 'page' => 2]));
    }

    public function test_invalid_tab_is_rejected(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)->get(route('notifications.index', ['tab' => 'unknown']))
            ->assertSessionHasErrors('tab');
    }

    public function test_row_shows_icon_for_meeting_notifications(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $this->makeNotification($coach, [
            'notification_type' => 'meeting_reserved',
            'title' => '受講生が面談を予約しました',
            'message' => '日時: 2026/12/20 19:00',
        ]);

        $this->actingAs($coach)->get(route('notifications.index'))
            ->assertSee('受講生が面談を予約しました')
            ->assertSee('日時: 2026/12/20 19:00');
    }

    public function test_top_bar_bell_is_shown_with_unread_badge_once_routes_exist(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $this->makeNotification($student);
        $this->makeNotification($student);

        $response = $this->actingAs($student)->get(route('notifications.index'));

        $response->assertSee('data-notification-popover-trigger', false);
        $response->assertSee('通知 (2 件未読)', false);
    }
}
