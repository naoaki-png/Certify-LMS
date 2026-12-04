<?php

declare(strict_types=1);

namespace Tests\Feature\Middleware;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * プラン機能(教材 / 面談 / チャット / 質問掲示板)のアクセス制限を、実際のルートで確認する。
 *
 * 受講中(in_progress)以外は 403。プロフィール系・ダッシュボード・受講登録・面談の詳細などは、
 * 修了後も使える(`active-learning` を付けていないルート)。
 */
class PlanFeatureAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{0: string}>
     */
    public static function planFeatureRoutes(): array
    {
        return [
            '教材' => ['learning.index'],
            '面談の履歴一覧' => ['meetings.index'],
            'チャット' => ['chat.index'],
            '質問掲示板' => ['qa-board.index'],
        ];
    }

    /**
     * @dataProvider planFeatureRoutes
     */
    public function test_graduated_student_is_forbidden_on_plan_feature(string $routeName): void
    {
        $student = User::factory()->student()->graduated()->create();

        $this->actingAs($student)->get(route($routeName))->assertForbidden();
    }

    /**
     * @dataProvider planFeatureRoutes
     */
    public function test_withdrawn_student_is_forbidden_on_plan_feature(string $routeName): void
    {
        $student = User::factory()->student()->withdrawn()->create();

        $this->actingAs($student)->get(route($routeName))->assertForbidden();
    }

    /**
     * @dataProvider planFeatureRoutes
     */
    public function test_in_progress_student_can_open_plan_feature(string $routeName): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $response = $this->actingAs($student)->get(route($routeName));

        $this->assertNotSame(403, $response->getStatusCode());
    }

    public function test_graduated_student_can_still_open_dashboard_and_enrollments(): void
    {
        $student = User::factory()->student()->graduated()->create();

        $this->actingAs($student)->get(route('dashboard.index'))->assertOk();
        $this->actingAs($student)->get(route('enrollments.index'))->assertOk();
    }

    public function test_graduated_student_can_still_view_and_cancel_own_meeting(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $meeting = Meeting::factory()->reserved()->forStudent($student)->create();

        $this->actingAs($student)->get(route('meetings.show', $meeting))->assertOk();
        $this->actingAs($student)->post(route('meetings.cancel', $meeting))->assertStatus(302);
    }

    public function test_in_progress_coach_can_open_chat_and_qa_board(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();

        $this->actingAs($coach)->get(route('chat.index'))->assertOk();
        $this->actingAs($coach)->get(route('qa-board.index'))->assertOk();
    }
}
