<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentGoal;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 個人目標の編集ページ・更新・削除。
 */
class UpdateDestroyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Enrollment, 2: EnrollmentGoal}
     */
    private function studentWithGoal(): array
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();
        $goal = EnrollmentGoal::factory()->forEnrollment($enrollment)->create([
            'title' => '元のタイトル',
            'description' => '元の詳細',
        ]);

        return [$student, $enrollment, $goal];
    }

    public function test_edit_page_shows_current_values_and_cancel_link(): void
    {
        [$student, $enrollment, $goal] = $this->studentWithGoal();

        $this->actingAs($student)->get(route('enrollment-goals.edit', $goal))
            ->assertOk()
            ->assertViewIs('enrollment-goal.edit')
            ->assertSee('元のタイトル')
            ->assertSee('元の詳細')
            ->assertSee(route('enrollments.show', $enrollment));
    }

    public function test_update_changes_fields_and_redirects_with_message(): void
    {
        [$student, $enrollment, $goal] = $this->studentWithGoal();

        $this->actingAs($student)->patch(route('enrollment-goals.update', $goal), [
            'title' => '新しいタイトル',
            'description' => '新しい詳細',
            'target_date' => '2027-02-01',
        ])
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $goal->refresh();
        $this->assertSame('新しいタイトル', $goal->title);
        $this->assertSame('新しい詳細', $goal->description);
        $this->assertSame('2027-02-01', $goal->target_date->toDateString());
    }

    public function test_update_with_empty_title_returns_to_edit_page_with_errors(): void
    {
        [$student, , $goal] = $this->studentWithGoal();

        $this->actingAs($student)
            ->from(route('enrollment-goals.edit', $goal))
            ->patch(route('enrollment-goals.update', $goal), ['title' => '', 'description' => '入力した詳細'])
            ->assertRedirect(route('enrollment-goals.edit', $goal))
            ->assertSessionHasErrors('title')
            ->assertSessionHasInput('description', '入力した詳細');

        $this->assertSame('元のタイトル', $goal->refresh()->title);
    }

    public function test_past_target_date_stays_savable_when_only_title_changes(): void
    {
        [$student, , $goal] = $this->studentWithGoal();
        $goal->update(['target_date' => now()->subDays(10)->toDateString()]);

        $this->actingAs($student)->patch(route('enrollment-goals.update', $goal), [
            'title' => 'タイトルだけ変更',
            'target_date' => now()->subDays(10)->toDateString(),
        ])->assertSessionHasNoErrors();

        $goal->refresh();
        $this->assertSame('タイトルだけ変更', $goal->title);
        $this->assertSame(now()->subDays(10)->toDateString(), $goal->target_date->toDateString());
    }

    public function test_target_date_can_be_changed_to_another_past_date(): void
    {
        [$student, , $goal] = $this->studentWithGoal();
        $goal->update(['target_date' => now()->subDays(10)->toDateString()]);

        $this->actingAs($student)->patch(route('enrollment-goals.update', $goal), [
            'title' => $goal->title,
            'target_date' => now()->subDays(20)->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame(now()->subDays(20)->toDateString(), $goal->refresh()->target_date->toDateString());
    }

    public function test_achieved_goal_can_be_edited_without_changing_achieved_at(): void
    {
        [$student, , $goal] = $this->studentWithGoal();
        $achievedAt = now()->subDays(2)->startOfSecond();
        $goal->forceFill(['achieved_at' => $achievedAt])->save();

        $this->actingAs($student)->patch(route('enrollment-goals.update', $goal), [
            'title' => '達成後に編集',
            'achieved_at' => now()->toDateTimeString(),
        ])->assertSessionHasNoErrors();

        $goal->refresh();
        $this->assertSame('達成後に編集', $goal->title);
        $this->assertTrue($goal->achieved_at->equalTo($achievedAt));
    }

    public function test_destroy_physically_deletes_goal_and_redirects_with_message(): void
    {
        [$student, $enrollment, $goal] = $this->studentWithGoal();

        $this->actingAs($student)->delete(route('enrollment-goals.destroy', $goal))
            ->assertRedirect(route('enrollments.show', $enrollment))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_achieved_goal_can_be_deleted(): void
    {
        [$student, , $goal] = $this->studentWithGoal();
        $goal->forceFill(['achieved_at' => now()])->save();

        $this->actingAs($student)->delete(route('enrollment-goals.destroy', $goal))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_unknown_goal_returns_404(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)->get(route('enrollment-goals.edit', (string) Str::ulid()))
            ->assertNotFound();
    }
}
