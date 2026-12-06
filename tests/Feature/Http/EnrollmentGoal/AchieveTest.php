<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 個人目標の達成マーク / 達成解除。
 */
class AchieveTest extends TestCase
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

    public function test_mark_achieved_sets_achieved_at(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs($student)->post(route('enrollment-goals.markAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $this->assertNotNull($goal->refresh()->achieved_at);
    }

    public function test_unmark_achieved_clears_achieved_at(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->achieved()->create();

        $this->actingAs($student)->delete(route('enrollment-goals.unmarkAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $this->assertNull($goal->refresh()->achieved_at);
    }

    public function test_marking_an_achieved_goal_again_does_nothing(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $achievedAt = now()->subDays(3)->startOfSecond();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();
        $goal->forceFill(['achieved_at' => $achievedAt])->save();

        $this->actingAs($student)->post(route('enrollment-goals.markAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $this->assertTrue($goal->refresh()->achieved_at->equalTo($achievedAt));
    }

    public function test_unmarking_an_unachieved_goal_does_nothing(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create();

        $this->actingAs($student)->delete(route('enrollment-goals.unmarkAchieved', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $this->assertNull($goal->refresh()->achieved_at);
    }
}
