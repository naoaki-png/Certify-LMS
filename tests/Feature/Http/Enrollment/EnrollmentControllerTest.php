<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 受講生向け EnrollmentController の HTTP 統合テスト。
 * 認可漏れ / FormRequest バリデーション失敗 / 代表的な正常系を網羅する。
 */
class EnrollmentControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_returns_student_enrollments_only(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $ownEnrollment = Enrollment::factory()->for($student)->create();
        $otherEnrollment = Enrollment::factory()->create();

        $response = $this->actingAs($student)->get(route('enrollments.index'));

        $response->assertOk();
        $response->assertViewIs('enrollment.index');
        $response->assertViewHas('enrollments', function ($enrollments) use ($ownEnrollment, $otherEnrollment) {
            return $enrollments->pluck('id')->contains($ownEnrollment->id)
                && ! $enrollments->pluck('id')->contains($otherEnrollment->id);
        });
    }

    public function test_index_for_coach_lists_only_assigned_certification_enrollments(): void
    {
        [$coach, $assignedCert, $otherCert] = $this->coachWithAssignedAndOtherCertification();
        $assigned = Enrollment::factory()->for($assignedCert)->learning()->create();
        $other = Enrollment::factory()->for($otherCert)->learning()->create();

        $response = $this->actingAs($coach)->get(route('enrollments.index'));

        $response->assertOk();
        $response->assertViewHas('enrollments', function ($enrollments) use ($assigned, $other) {
            return $enrollments->pluck('id')->contains($assigned->id)
                && ! $enrollments->pluck('id')->contains($other->id)
                && $enrollments->total() === 1;
        });
    }

    public function test_index_for_coach_with_keyword_still_excludes_unassigned_certification(): void
    {
        [$coach, $assignedCert, $otherCert] = $this->coachWithAssignedAndOtherCertification();
        $student = User::factory()->student()->inProgress()->create(['name' => '検索対象 太郎']);
        $assigned = Enrollment::factory()->for($student)->for($assignedCert)->learning()->create();
        $other = Enrollment::factory()->for($student)->for($otherCert)->learning()->create();

        $response = $this->actingAs($coach)->get(route('enrollments.index', ['keyword' => '検索対象']));

        $response->assertOk();
        $response->assertViewHas('enrollments', function ($enrollments) use ($assigned, $other) {
            return $enrollments->pluck('id')->contains($assigned->id)
                && ! $enrollments->pluck('id')->contains($other->id)
                && $enrollments->total() === 1;
        });
    }

    public function test_index_for_coach_total_and_pages_count_only_assigned_enrollments(): void
    {
        [$coach, $assignedCert, $otherCert] = $this->coachWithAssignedAndOtherCertification();
        Enrollment::factory()->count(21)->for($assignedCert)->learning()->create();
        Enrollment::factory()->count(5)->for($otherCert)->learning()->create();

        $response = $this->actingAs($coach)->get(route('enrollments.index', ['page' => 2]));

        $response->assertOk();
        $response->assertViewHas('enrollments', function ($enrollments) {
            return $enrollments->total() === 21
                && $enrollments->lastPage() === 2
                && $enrollments->count() === 1;
        });
    }

    public function test_index_for_coach_excludes_unassigned_history_certification(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $cert->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDay(),
            'unassigned_at' => now(),
        ]);
        $enrollment = Enrollment::factory()->for($cert)->learning()->create();

        $response = $this->actingAs($coach)->get(route('enrollments.index'));

        $response->assertOk();
        $response->assertViewHas('enrollments', function ($enrollments) use ($enrollment) {
            return ! $enrollments->pluck('id')->contains($enrollment->id);
        });
    }

    public function test_index_for_coach_without_assignment_is_empty(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        Enrollment::factory()->count(2)->learning()->create();

        $response = $this->actingAs($coach)->get(route('enrollments.index'));

        $response->assertOk();
        $response->assertViewHas('enrollments', fn ($enrollments) => $enrollments->total() === 0);
    }

    public function test_index_for_admin_lists_all_certification_enrollments(): void
    {
        $admin = User::factory()->admin()->inProgress()->create();
        $first = Enrollment::factory()->learning()->create();
        $second = Enrollment::factory()->learning()->create();

        $response = $this->actingAs($admin)->get(route('enrollments.index'));

        $response->assertOk();
        $response->assertViewHas('enrollments', function ($enrollments) use ($first, $second) {
            return $enrollments->pluck('id')->contains($first->id)
                && $enrollments->pluck('id')->contains($second->id);
        });
    }

    public function test_show_allows_owner_student(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->create();

        $response = $this->actingAs($student)->get(route('enrollments.show', $enrollment));

        $response->assertOk();
        $response->assertViewIs('enrollment.show');
    }

    public function test_show_forbids_other_student(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherEnrollment = Enrollment::factory()->create();

        $response = $this->actingAs($student)->get(route('enrollments.show', $otherEnrollment));

        $response->assertForbidden();
    }

    public function test_store_creates_enrollment_for_published_certification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $response = $this->actingAs($student)->post(route('enrollments.store'), [
            'certification_id' => $certification->id,
            'exam_date' => now()->addMonth()->toDateString(),
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('enrollments', [
            'user_id' => $student->id,
            'certification_id' => $certification->id,
            'status' => EnrollmentStatus::Learning->value,
            'current_term' => 'basic_learning',
        ]);
        $this->assertDatabaseHas('enrollment_status_logs', [
            'changed_reason' => '新規登録',
            'changed_by_user_id' => $student->id,
        ]);
    }

    public function test_store_returns_404_for_draft_certification(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->draft()->create();

        $response = $this->actingAs($student)->postJson(route('enrollments.store'), [
            'certification_id' => $certification->id,
        ]);

        // FormRequest の exists ルールで弾かれる
        $this->assertContains($response->status(), [404, 422]);
        $this->assertDatabaseCount('enrollments', 0);
    }

    public function test_store_returns_409_for_duplicate_enrollment(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        Enrollment::factory()->for($student)->for($certification)->create();

        $response = $this->actingAs($student)->postJson(route('enrollments.store'), [
            'certification_id' => $certification->id,
        ]);

        $this->assertSame(409, $response->status());
    }

    public function test_store_returns_422_when_exam_date_is_today_or_before(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $response = $this->actingAs($student)->postJson(route('enrollments.store'), [
            'certification_id' => $certification->id,
            'exam_date' => now()->toDateString(),
        ]);

        $this->assertSame(422, $response->status());
    }

    public function test_store_accepts_nullable_exam_date(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        $response = $this->actingAs($student)->post(route('enrollments.store'), [
            'certification_id' => $certification->id,
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('enrollments', [
            'user_id' => $student->id,
            'certification_id' => $certification->id,
            'exam_date' => null,
        ]);
    }

    public function test_graduated_student_cannot_use_student_only_routes(): void
    {
        // Arrange
        $graduated = User::factory()->student()->graduated()->create();
        $certification = Certification::factory()->published()->create();

        // Act: 自己登録は student + active-learning 専用 route
        $response = $this->actingAs($graduated)->postJson(route('enrollments.store'), [
            'certification_id' => $certification->id,
        ]);

        // Assert: active-learning Middleware で 403
        $response->assertForbidden();
    }

    public function test_coach_cannot_use_student_only_routes(): void
    {
        // Arrange
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();

        // Act: 自己登録は student 専用 route
        $response = $this->actingAs($coach)->postJson(route('enrollments.store'), [
            'certification_id' => $certification->id,
        ]);

        // Assert: role:student Middleware で 403
        $response->assertForbidden();
    }

    public function test_unauthenticated_user_is_redirected_to_login(): void
    {
        $response = $this->get(route('enrollments.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_destroy_soft_deletes_own_learning_enrollment(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();

        $response = $this->actingAs($student)->delete(route('enrollments.destroy', $enrollment));

        $response->assertRedirect(route('enrollments.index'));
        $this->assertSoftDeleted('enrollments', ['id' => $enrollment->id]);
    }

    public function test_destroy_rejects_other_student(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherEnrollment = Enrollment::factory()->learning()->create();

        $response = $this->actingAs($student)->deleteJson(route('enrollments.destroy', $otherEnrollment));

        $response->assertForbidden();
    }

    public function test_destroy_rejects_passed_enrollment(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->passed()->create();

        $response = $this->actingAs($student)->deleteJson(route('enrollments.destroy', $enrollment));

        // Policy::delete で status=Learning に絞っているため 403
        $response->assertForbidden();
    }

    public function test_resume_transitions_failed_to_learning_for_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->failed()->create();

        $response = $this->actingAs($student)->post(route('enrollments.resume', $enrollment));

        $response->assertRedirect();
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);
        $this->assertDatabaseHas('enrollment_status_logs', [
            'enrollment_id' => $enrollment->id,
            'from_status' => EnrollmentStatus::Failed->value,
            'to_status' => EnrollmentStatus::Learning->value,
            'changed_by_user_id' => $student->id,
            'changed_reason' => '再挑戦',
        ]);
    }

    public function test_resume_rejects_learning_enrollment(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $enrollment = Enrollment::factory()->for($student)->learning()->create();

        $response = $this->actingAs($student)->postJson(route('enrollments.resume', $enrollment));

        // Policy::resume で status=Failed に絞っているため 403
        $response->assertForbidden();
    }

    public function test_receive_certificate_succeeds_when_eligible(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        $exam = MockExam::factory()->for($certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);

        Storage::fake('private');

        $response = $this->actingAs($student)->post(route('enrollments.receiveCertificate', $enrollment));

        $response->assertRedirect(route('enrollments.show', $enrollment));
        $this->assertSame(EnrollmentStatus::Passed, $enrollment->fresh()->status);
        $this->assertDatabaseHas('certificates', ['enrollment_id' => $enrollment->id]);
    }

    public function test_receive_certificate_returns_409_when_not_eligible(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($student)->for($certification)->learning()->create();
        // 公開模試 0 件で eligibility false

        $response = $this->actingAs($student)->postJson(route('enrollments.receiveCertificate', $enrollment));

        $this->assertSame(409, $response->status());
        $this->assertSame(EnrollmentStatus::Learning, $enrollment->fresh()->status);
    }

    public function test_receive_certificate_returns_403_for_non_owner(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $otherEnrollment = Enrollment::factory()->learning()->create();

        $response = $this->actingAs($student)->postJson(route('enrollments.receiveCertificate', $otherEnrollment));

        $response->assertForbidden();
    }

    public function test_receive_certificate_returns_403_for_graduated_student(): void
    {
        $graduated = User::factory()->student()->graduated()->create();
        $enrollment = Enrollment::factory()->for($graduated)->learning()->create();

        $response = $this->actingAs($graduated)->postJson(route('enrollments.receiveCertificate', $enrollment));

        // active-learning Middleware で 403
        $response->assertForbidden();
    }

    /**
     * 担当資格 1 つと、担当外の資格 1 つを持つコーチを用意する。
     *
     * @return array{0: User, 1: Certification, 2: Certification}
     */
    private function coachWithAssignedAndOtherCertification(): array
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create();
        $assignedCert = Certification::factory()->published()->create();
        $otherCert = Certification::factory()->published()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $assignedCert->id,
            'user_id' => $coach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        return [$coach, $assignedCert, $otherCert];
    }
}
