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
 * 個人目標の認可: 受講生本人だけが操作でき、他人・コーチ・管理者・修了済みなどは 403、未ログインはログインへ。
 * あわせて、受講登録の論理削除 / 物理削除と目標の関係も確かめる。
 */
class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 5 つの操作(追加は別)を、ユーザーごとに順に送って、応答コードを返す。
     *
     * @return list<int>
     */
    private function statusesForAllOperations(?User $user, Enrollment $enrollment, EnrollmentGoal $goal): array
    {
        $client = $user === null ? $this : $this->actingAs($user);

        return [
            $client->post(route('enrollments.goals.store', $enrollment), ['title' => '追加'])->getStatusCode(),
            $client->get(route('enrollment-goals.edit', $goal))->getStatusCode(),
            $client->patch(route('enrollment-goals.update', $goal), ['title' => '更新'])->getStatusCode(),
            $client->post(route('enrollment-goals.markAchieved', $goal))->getStatusCode(),
            $client->delete(route('enrollment-goals.unmarkAchieved', $goal))->getStatusCode(),
            $client->delete(route('enrollment-goals.destroy', $goal))->getStatusCode(),
        ];
    }

    /**
     * @return array{0: Enrollment, 1: EnrollmentGoal}
     */
    private function enrollmentWithGoal(?User $owner = null): array
    {
        $owner ??= User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($owner)->learning()->create();

        return [$enrollment, EnrollmentGoal::factory()->forEnrollment($enrollment)->create()];
    }

    public function test_other_student_gets_403_on_every_operation(): void
    {
        [$enrollment, $goal] = $this->enrollmentWithGoal();
        $other = User::factory()->student()->inProgress()->create();

        $this->assertSame([403, 403, 403, 403, 403, 403], $this->statusesForAllOperations($other, $enrollment, $goal));
        $this->assertDatabaseCount('enrollment_goals', 1);
        $this->assertSame('過去問を 1 年分解き終える', $goal->refresh()->title);
    }

    public function test_coach_and_admin_get_403_on_every_operation(): void
    {
        [$enrollment, $goal] = $this->enrollmentWithGoal();
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $enrollment->certification_id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $this->assertSame([403, 403, 403, 403, 403, 403], $this->statusesForAllOperations($coach, $enrollment, $goal));
        $this->assertSame([403, 403, 403, 403, 403, 403], $this->statusesForAllOperations($admin, $enrollment, $goal));
        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        [$enrollment, $goal] = $this->enrollmentWithGoal();

        $this->post(route('enrollments.goals.store', $enrollment), ['title' => '追加'])->assertRedirect(route('login'));
        $this->patch(route('enrollment-goals.update', $goal), ['title' => '更新'])->assertRedirect(route('login'));
        $this->post(route('enrollment-goals.markAchieved', $goal))->assertRedirect(route('login'));
    }

    public function test_graduated_student_gets_403_on_every_operation(): void
    {
        $graduated = User::factory()->student()->graduated()->create();
        [$enrollment, $goal] = $this->enrollmentWithGoal($graduated);

        $this->assertSame([403, 403, 403, 403, 403, 403], $this->statusesForAllOperations($graduated, $enrollment, $goal));
        $this->assertDatabaseCount('enrollment_goals', 1);
    }

    public function test_withdrawn_student_gets_403_on_every_operation(): void
    {
        $withdrawn = User::factory()->student()->withdrawn()->create();
        [$enrollment, $goal] = $this->enrollmentWithGoal($withdrawn);

        $this->assertSame([403, 403, 403, 403, 403, 403], $this->statusesForAllOperations($withdrawn, $enrollment, $goal));
    }

    public function test_invited_student_gets_403_on_every_operation(): void
    {
        $invited = User::factory()->student()->invited()->create();
        [$enrollment, $goal] = $this->enrollmentWithGoal($invited);

        $this->assertSame([403, 403, 403, 403, 403, 403], $this->statusesForAllOperations($invited, $enrollment, $goal));
    }

    public function test_soft_deleting_enrollment_keeps_goals(): void
    {
        [$enrollment, $goal] = $this->enrollmentWithGoal();

        $enrollment->delete();

        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
        $this->assertDatabaseHas('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_force_deleting_enrollment_deletes_goals(): void
    {
        [$enrollment, $goal] = $this->enrollmentWithGoal();

        $enrollment->forceDelete();

        $this->assertDatabaseMissing('enrollment_goals', ['id' => $goal->id]);
    }

    public function test_goal_of_another_certification_stays_separate(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $first = Enrollment::factory()->for($student)->for(Certification::factory()->published())->learning()->create();
        $second = Enrollment::factory()->for($student)->for(Certification::factory()->published())->learning()->create();
        EnrollmentGoal::factory()->forEnrollment($first)->create(['title' => '最初の資格']);

        $this->assertCount(0, $second->goals);
        $this->assertCount(1, $first->goals);
    }
}
