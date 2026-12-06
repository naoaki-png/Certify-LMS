<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 個人目標の追加(POST /enrollments/{enrollment}/goals)。
 */
class StoreTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Enrollment}
     */
    private function studentWithEnrollment(): array
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();

        return [$student, $enrollment];
    }

    public function test_adds_goal_with_title_only(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '過去問を解く'])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $goal = EnrollmentGoal::query()->where('enrollment_id', $enrollment->id)->firstOrFail();
        $this->assertSame('過去問を解く', $goal->title);
        $this->assertNull($goal->description);
        $this->assertNull($goal->target_date);
        $this->assertNull($goal->achieved_at);
    }

    public function test_adds_goal_with_all_fields(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)->post(route('enrollments.goals.store', $enrollment), [
            'title' => '模試を受ける',
            'description' => '第 1 回の模試',
            'target_date' => '2027-01-15',
        ])->assertSessionHasNoErrors();

        $goal = EnrollmentGoal::query()->where('enrollment_id', $enrollment->id)->firstOrFail();
        $this->assertSame('第 1 回の模試', $goal->description);
        $this->assertSame('2027-01-15', $goal->target_date->toDateString());

        $this->actingAs($student)->get(route('enrollments.show', $enrollment))
            ->assertOk()
            ->assertSee('模試を受ける')
            ->assertSee('期日: 2027-01-15');
    }

    public function test_title_is_required(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)
            ->from(route('enrollments.show', $enrollment))
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '', 'description' => '詳細だけ'])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHasErrors('title')
            ->assertSessionHasInput('description', '詳細だけ');

        $this->assertDatabaseCount('enrollment_goals', 0);
    }

    public function test_title_length_boundary(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => str_repeat('あ', 100)])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('enrollment_goals', 1);

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => str_repeat('あ', 101)])
            ->assertSessionHasErrors('title');
        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_description_length_boundary(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '目標', 'description' => str_repeat('あ', 1000)])
            ->assertSessionHasNoErrors();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '目標', 'description' => str_repeat('あ', 1001)])
            ->assertSessionHasErrors('description');

        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_target_date_accepts_past_today_and_future(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        foreach ([now()->subDay(), now(), now()->addDay()] as $i => $date) {
            $this->actingAs($student)
                ->post(route('enrollments.goals.store', $enrollment), [
                    'title' => '期日'.$i,
                    'target_date' => $date->toDateString(),
                ])
                ->assertSessionHasNoErrors();
        }

        $this->assertDatabaseCount('enrollment_goals', 3);
    }

    public function test_target_date_after_exam_date_is_allowed(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create(['exam_date' => now()->addMonth()->toDateString()]);

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), [
                'title' => '受験後の目標',
                'target_date' => now()->addMonths(2)->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_target_date_must_be_a_date(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '目標', 'target_date' => 'あした'])
            ->assertSessionHasErrors('target_date');
    }

    public function test_achieved_at_in_request_is_ignored(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '目標', 'achieved_at' => now()->toDateTimeString()])
            ->assertSessionHasNoErrors();

        $this->assertNull(EnrollmentGoal::query()->firstOrFail()->achieved_at);
    }

    public function test_no_limit_on_number_of_goals(): void
    {
        [$student, $enrollment] = $this->studentWithEnrollment();
        EnrollmentGoal::factory()->forEnrollment($enrollment)->count(30)->create();

        $this->actingAs($student)
            ->post(route('enrollments.goals.store', $enrollment), ['title' => '31 件目'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('enrollment_goals', 31);
    }
}
