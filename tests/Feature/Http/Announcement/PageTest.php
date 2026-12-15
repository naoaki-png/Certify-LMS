<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Announcement;

use App\Models\Announcement;
use App\Models\User;
use Database\Seeders\AnnouncementSeeder;
use Database\Seeders\CertificationCategorySeeder;
use Database\Seeders\CertificationSeeder;
use Database\Seeders\EnrollmentSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 配信履歴の画面・アクセス制御・受講生側の通知詳細・初期データ。
 */
class PageTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_is_newest_first_twenty_per_page(): void
    {
        $admin = User::factory()->admin()->create();
        foreach (range(1, 21) as $i) {
            Announcement::factory()->create(['title' => sprintf('お知らせ%02d', $i), 'dispatched_at' => now()->subHours(30 - $i)]);
        }

        $this->actingAs($admin)->get(route('admin.announcements.index'))
            ->assertOk()
            ->assertSeeInOrder(['お知らせ21', 'お知らせ20'])
            ->assertDontSee('お知らせ01');
        $this->actingAs($admin)->get(route('admin.announcements.index', ['page' => 2]))->assertSee('お知らせ01');
    }

    public function test_empty_history_create_form_and_detail(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.announcements.index'))->assertSee('まだ配信履歴がありません');
        $this->actingAs($admin)->get(route('admin.announcements.create'))->assertOk()->assertSee('全受講生');

        $announcement = Announcement::factory()->create(['body' => '詳しい本文', 'dispatched_count' => 0]);
        $this->actingAs($admin)->get(route('admin.announcements.show', $announcement))
            ->assertOk()
            ->assertSee('詳しい本文')
            ->assertSee('0 件');
        $this->actingAs($admin)->get('/admin/announcements/unknown')->assertNotFound();
    }

    public function test_only_admin_can_use_announcements(): void
    {
        $announcement = Announcement::factory()->create();
        $urls = [
            route('admin.announcements.index'),
            route('admin.announcements.create'),
            route('admin.announcements.show', $announcement),
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertRedirect(route('login'));
        }
        foreach ([User::factory()->student()->create(), User::factory()->coach()->create()] as $user) {
            foreach ($urls as $url) {
                $this->actingAs($user)->get($url)->assertForbidden();
            }
            $this->actingAs($user)->post(route('admin.announcements.store'), [])->assertForbidden();
        }
    }

    public function test_there_is_no_edit_or_delete_route(): void
    {
        $admin = User::factory()->admin()->create();
        $announcement = Announcement::factory()->create();

        $this->actingAs($admin)->delete("/admin/announcements/{$announcement->id}")->assertStatus(405);
        $this->actingAs($admin)->get("/admin/announcements/{$announcement->id}/edit")->assertNotFound();
    }

    public function test_opening_the_notification_detail_marks_it_read_once(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->inProgress()->create();
        $this->actingAs($admin)->post(route('admin.announcements.store'), [
            'title' => '件名', 'body' => '全文', 'target_type' => 'all_students',
        ]);
        $notification = $student->notifications()->firstOrFail();

        $this->actingAs($student)->get(route('notifications.show', $notification))
            ->assertOk()
            ->assertSee('全文')
            ->assertSee('運営からのお知らせ');
        $readAt = $notification->fresh()->read_at;
        $this->assertNotNull($readAt);

        $this->travel(1)->hours();
        $this->actingAs($student)->get(route('notifications.show', $notification));
        $this->assertTrue($notification->fresh()->read_at->equalTo($readAt));

        $this->actingAs($student)->post(route('notifications.markAsRead', $notification))
            ->assertRedirect(route('notifications.show', $notification->id));
    }

    public function test_seeder_creates_three_kinds_with_notifications(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $this->seed([UserSeeder::class, CertificationCategorySeeder::class, CertificationSeeder::class, EnrollmentSeeder::class, AnnouncementSeeder::class]);

        $this->assertEqualsCanonicalizing(
            ['all_students', 'certification', 'user'],
            Announcement::all()->map(fn (Announcement $a) => $a->target_type->value)->all(),
        );
        $student = User::where('email', 'student@certify-lms.test')->firstOrFail();
        $this->assertSame(3, $student->notifications()->count());
    }
}
