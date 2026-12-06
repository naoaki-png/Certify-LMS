<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 受講登録詳細の「個人目標」一覧(表示順・0 件・閲覧できるロール・件数表示)。
 */
class ListTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Enrollment}
     */
    private function studentWithEnrollment(): array
    {
        $student = User::factory()->student()->inProgress()->create();

        return [$student, Enrollment::factory()->for($student)->learning()->create()];
    }

    /**
     * @return list<string>
     */
    private function titlesOnShowPage(User $viewer, Enrollment $enrollment): array
    {
        $response = $this->actingAs($viewer)->get(route('enrollments.show', $enrollment))->assertOk();

        return $response->viewData('enrollment')->goals->pluck('title')->all();
    }

    private function assignedCoach(Certification $certification): User
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $certification->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        return $coach;
    }

    public function test_unachieved_goals_come_first_then_achieved(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->achieved()->dueOn(now()->subDays(5)->toDateString())->create(['title' => '達成済み']);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn(now()->addDays(20)->toDateString())->create(['title' => '未達成・遠い']);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn(now()->addDays(2)->toDateString())->create(['title' => '未達成・近い']);

        $this->assertSame(['未達成・近い', '未達成・遠い', '達成済み'], $this->titlesOnShowPage($student, $enrollment));
    }

    public function test_same_target_date_puts_newer_goal_first(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $date = now()->addDays(5)->toDateString();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn($date)->create(['title' => '古い', 'created_at' => now()->subHours(2)]);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn($date)->create(['title' => '新しい', 'created_at' => now()->subHour()]);

        $this->assertSame(['新しい', '古い'], $this->titlesOnShowPage($student, $enrollment));
    }

    public function test_goals_without_target_date_come_after_goals_with_one(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->withoutTargetDate()->create(['title' => '期日なし・新しい', 'created_at' => now()->subHour()]);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->withoutTargetDate()->create(['title' => '期日なし・古い', 'created_at' => now()->subHours(3)]);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn(now()->addDays(90)->toDateString())->create(['title' => '期日あり・遠い']);

        $this->assertSame(['期日あり・遠い', '期日なし・新しい', '期日なし・古い'], $this->titlesOnShowPage($student, $enrollment));
    }

    public function test_past_target_date_is_not_hidden_and_sorts_first(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn(now()->addDays(3)->toDateString())->create(['title' => '未来']);
        EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn(now()->subDays(3)->toDateString())->create(['title' => '過去']);

        $this->assertSame(['過去', '未来'], $this->titlesOnShowPage($student, $enrollment));
    }

    public function test_all_goals_are_shown_without_pagination(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->count(30)->create();

        $this->assertCount(30, $this->titlesOnShowPage($student, $enrollment));
    }

    public function test_empty_message_differs_between_student_and_staff(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $admin = User::factory()->admin()->create();

        $this->actingAs($student)->get(route('enrollments.show', $enrollment))
            ->assertSee('まだ目標が登録されていません。');
        $this->actingAs($admin)->get(route('enrollments.show', $enrollment))
            ->assertSee('この受講生はまだ目標を登録していません。');
    }

    public function test_date_formats_and_achieved_marker(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->dueOn('2027-03-01')->create(['title' => '表示確認']);
        $goal->forceFill(['achieved_at' => '2027-02-20 10:00:00'])->save();

        $this->actingAs($student)->get(route('enrollments.show', $enrollment))
            ->assertSee('期日: 2027-03-01')
            ->assertSee('達成: 2027-02-20');
    }

    public function test_assigned_coach_can_view_goals_but_has_no_controls(): void
    {
        [, $enrollment] = $this->studentWithEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => 'コーチが見る目標']);
        $coach = $this->assignedCoach($enrollment->certification);

        $this->actingAs($coach)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('コーチが見る目標')
            ->assertDontSee('目標を追加')
            ->assertDontSee(route('enrollment-goals.edit', $goal))
            ->assertDontSee(route('enrollment-goals.markAchieved', $goal))
            ->assertDontSee(route('enrollment-goals.destroy', $goal));
    }

    public function test_unassigned_coach_gets_403_on_enrollment_detail(): void
    {
        [, $enrollment] = $this->studentWithEnrollment();
        $coach = $this->assignedCoach(Certification::factory()->published()->create());

        $this->actingAs($coach)->get(route('enrollments.show', $enrollment))->assertForbidden();
    }

    public function test_admin_can_view_goals_but_has_no_controls(): void
    {
        [, $enrollment] = $this->studentWithEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '管理者が見る目標']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('管理者が見る目標')
            ->assertDontSee('目標を追加')
            ->assertDontSee(route('enrollment-goals.edit', $goal));
    }

    public function test_other_student_cannot_open_enrollment_detail(): void
    {
        [, $enrollment] = $this->studentWithEnrollment();
        $other = User::factory()->student()->inProgress()->create();

        $this->actingAs($other)->get(route('enrollments.show', $enrollment))->assertForbidden();
    }

    public function test_graduated_student_does_not_see_goals_card(): void
    {
        $student = User::factory()->student()->graduated()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->create(['title' => '修了後は見えない目標']);

        $this->actingAs($student)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertDontSee('修了後は見えない目標')
            ->assertDontSee('目標を追加');
    }

    public function test_student_index_shows_goals_count(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->count(3)->create();

        $response = $this->actingAs($student)->get(route('enrollments.index'))->assertOk();

        $this->assertSame(3, $response->viewData('enrollments')->first()->goals_count);
        $response->assertSee('3 件');
    }
}
