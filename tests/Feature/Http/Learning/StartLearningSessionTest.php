<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Learning;

use App\Enums\ContentStatus;
use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * StartLearningSession ミドルウェア(Section 詳細の学習セッション自動開始)の HTTP 統合テスト。
 *
 * 閲覧できない応答(404 / 403)のときは、学習セッションを開始せず、
 * 受講生がすでに持っている open セッションも閉じないことを確認する。
 */
class StartLearningSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_starts_session_when_section_is_viewable(): void
    {
        [$student, $section] = $this->buildSection(Certification::factory()->published(), EnrollmentStatus::Learning);

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertOk();

        $this->assertSame(1, LearningSession::query()->where('user_id', $student->id)->count());
        $this->assertDatabaseHas('learning_sessions', [
            'user_id' => $student->id,
            'section_id' => $section->id,
            'ended_at' => null,
        ]);
    }

    public function test_does_not_start_session_when_section_is_draft(): void
    {
        [$student, $section] = $this->buildSection(
            Certification::factory()->published(),
            EnrollmentStatus::Learning,
            sectionStatus: ContentStatus::Draft,
        );

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertNotFound();

        $this->assertSame(0, LearningSession::query()->where('user_id', $student->id)->count());
    }

    public function test_does_not_start_session_when_part_is_draft(): void
    {
        [$student, $section] = $this->buildSection(
            Certification::factory()->published(),
            EnrollmentStatus::Learning,
            partStatus: ContentStatus::Draft,
        );

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertNotFound();

        $this->assertSame(0, LearningSession::query()->where('user_id', $student->id)->count());
    }

    public function test_does_not_start_session_when_certification_is_archived(): void
    {
        [$student, $section] = $this->buildSection(Certification::factory()->archived(), EnrollmentStatus::Learning);

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertNotFound();

        $this->assertSame(0, LearningSession::query()->where('user_id', $student->id)->count());
    }

    public function test_does_not_start_session_when_enrollment_is_failed(): void
    {
        [$student, $section] = $this->buildSection(Certification::factory()->published(), EnrollmentStatus::Failed);

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertForbidden();

        $this->assertSame(0, LearningSession::query()->where('user_id', $student->id)->count());
    }

    public function test_keeps_existing_open_session_when_response_is_404(): void
    {
        [$student, $section] = $this->buildSection(Certification::factory()->archived(), EnrollmentStatus::Learning);
        $openSession = LearningSession::factory()
            ->forUser($student)
            ->forEnrollment($student->enrollments()->first())
            ->open()
            ->create();

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertNotFound();

        $this->assertDatabaseHas('learning_sessions', [
            'id' => $openSession->id,
            'ended_at' => null,
        ]);
        $this->assertSame(1, LearningSession::query()->where('user_id', $student->id)->count());
    }

    public function test_keeps_existing_open_session_when_response_is_403(): void
    {
        [$student, $section] = $this->buildSection(Certification::factory()->published(), EnrollmentStatus::Failed);
        $openSession = LearningSession::factory()
            ->forUser($student)
            ->forEnrollment($student->enrollments()->first())
            ->open()
            ->create();

        $this->actingAs($student)->get(route('learning.sections.show', $section))->assertForbidden();

        $this->assertDatabaseHas('learning_sessions', [
            'id' => $openSession->id,
            'ended_at' => null,
        ]);
        $this->assertSame(1, LearningSession::query()->where('user_id', $student->id)->count());
    }

    /**
     * 受講登録済みの受講生と、その資格配下の Section を作る。
     *
     * @param Factory<Certification> $certification
     *
     * @return array{0: User, 1: Section}
     */
    private function buildSection(
        $certification,
        EnrollmentStatus $enrollmentStatus,
        ContentStatus $partStatus = ContentStatus::Published,
        ContentStatus $sectionStatus = ContentStatus::Published,
    ): array {
        $student = User::factory()->student()->inProgress()->create();
        $certification = $certification->create();
        Enrollment::factory()->for($student)->for($certification)->state(['status' => $enrollmentStatus->value])->create();

        $part = Part::factory()->for($certification)->create(['status' => $partStatus->value]);
        $chapter = Chapter::factory()->for($part)->create(['status' => ContentStatus::Published->value]);
        $section = Section::factory()->for($chapter)->create([
            'status' => $sectionStatus->value,
            'body' => '# テスト本文',
        ]);

        return [$student, $section];
    }
}
