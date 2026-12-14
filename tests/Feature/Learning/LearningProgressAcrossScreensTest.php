<?php

declare(strict_types=1);

namespace Tests\Feature\Learning;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Plan;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Models\User;
use App\Services\Learning\ProgressSummary;
use App\UseCases\Dashboard\FetchStudentDashboardAction;
use App\UseCases\Learning\ShowEnrollmentAction;
use App\UseCases\Learning\ShowPartAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 学習進捗の数値が、受講登録詳細・学習画面・受講生ダッシュボード・Part 画面で
 * 変わらないことを確かめるテスト。
 *
 * 教材の構成(公開 = pub / 非公開 = draft):
 * - Part A (pub)
 *   - Chapter A1 (pub): s1 (pub), s2 (pub), s3 (draft)
 *   - Chapter A2 (pub): s4 (pub)
 *   - Chapter A3 (pub): Section なし
 *   - Chapter A4 (draft): s5 (pub)
 * - Part B (draft)
 *   - Chapter B1 (pub): s6 (pub)
 * - Part C (pub)
 *   - Chapter C1 (pub): s7 (pub)
 *
 * 数える対象は「公開の Part → 公開の Chapter → 公開の Section」だけ:
 * Section 4 件(s1, s2, s4, s7)/ Chapter 4 件(A1, A2, A3, C1)/ Part 2 件(A, C)。
 */
class LearningProgressAcrossScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Enrollment $enrollment;

    private Part $partA;

    /** @var array<string, Chapter> */
    private array $chapters = [];

    /** @var array<string, Section> */
    private array $sections = [];

    protected function setUp(): void
    {
        parent::setUp();

        $plan = Plan::factory()->published()->create();
        $this->student = User::factory()->student()->inProgress()->withPlan($plan)->create();
        $certification = Certification::factory()->published()->create();
        $this->enrollment = Enrollment::factory()
            ->for($this->student)
            ->for($certification)
            ->learning()
            ->create();

        $this->partA = Part::factory()->forCertification($certification)->published()->create(['order' => 1]);
        $partB = Part::factory()->forCertification($certification)->draft()->create(['order' => 2]);
        $partC = Part::factory()->forCertification($certification)->published()->create(['order' => 3]);

        $this->chapters['A1'] = Chapter::factory()->forPart($this->partA)->published()->create(['order' => 1]);
        $this->chapters['A2'] = Chapter::factory()->forPart($this->partA)->published()->create(['order' => 2]);
        $this->chapters['A3'] = Chapter::factory()->forPart($this->partA)->published()->create(['order' => 3]);
        $this->chapters['A4'] = Chapter::factory()->forPart($this->partA)->draft()->create(['order' => 4]);
        $this->chapters['B1'] = Chapter::factory()->forPart($partB)->published()->create(['order' => 1]);
        $this->chapters['C1'] = Chapter::factory()->forPart($partC)->published()->create(['order' => 1]);

        $this->sections['s1'] = Section::factory()->forChapter($this->chapters['A1'])->published()->create(['order' => 1]);
        $this->sections['s2'] = Section::factory()->forChapter($this->chapters['A1'])->published()->create(['order' => 2]);
        $this->sections['s3'] = Section::factory()->forChapter($this->chapters['A1'])->draft()->create(['order' => 3]);
        $this->sections['s4'] = Section::factory()->forChapter($this->chapters['A2'])->published()->create(['order' => 1]);
        $this->sections['s5'] = Section::factory()->forChapter($this->chapters['A4'])->published()->create(['order' => 1]);
        $this->sections['s6'] = Section::factory()->forChapter($this->chapters['B1'])->published()->create(['order' => 1]);
        $this->sections['s7'] = Section::factory()->forChapter($this->chapters['C1'])->published()->create(['order' => 1]);
    }

    public function test_enrollment_detail_for_staff_shows_progress_on_the_way(): void
    {
        $this->markRead('s1', 's2', 's3', 's5', 's6');
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->get(route('enrollments.show', $this->enrollment));

        $response->assertOk();
        $this->assertProgressOnTheWay($response->viewData('progress'));
    }

    public function test_learning_enrollment_page_shows_progress_on_the_way(): void
    {
        $this->markRead('s1', 's2', 's3', 's5', 's6');

        $data = app(ShowEnrollmentAction::class)($this->enrollment);

        $this->assertProgressOnTheWay($data['progress']);
    }

    public function test_learning_enrollment_page_shows_progress_when_everything_is_read(): void
    {
        $this->markRead('s1', 's2', 's3', 's4', 's5', 's6', 's7');

        $progress = app(ShowEnrollmentAction::class)($this->enrollment)['progress'];

        $this->assertSame(4, $progress->sectionsCompleted);
        $this->assertSame(1.0, $progress->sectionCompletionRatio);
        // Section が無い Chapter A3 は「完了」に数えない
        $this->assertSame(3, $progress->chaptersCompleted);
        $this->assertSame(0.75, $progress->chapterCompletionRatio);
        $this->assertSame(2, $progress->partsCompleted);
        $this->assertSame(1.0, $progress->partCompletionRatio);
        $this->assertSame(1.0, $progress->overallCompletionRatio);
    }

    public function test_learning_enrollment_page_shows_zero_when_nothing_is_read(): void
    {
        $progress = app(ShowEnrollmentAction::class)($this->enrollment)['progress'];

        $this->assertSame(4, $progress->sectionsTotal);
        $this->assertSame(0, $progress->sectionsCompleted);
        $this->assertSame(0.0, $progress->sectionCompletionRatio);
        $this->assertSame(0, $progress->chaptersCompleted);
        $this->assertSame(0, $progress->partsCompleted);
        $this->assertSame(0.0, $progress->overallCompletionRatio);
    }

    public function test_learning_enrollment_page_shows_zero_when_certification_has_no_contents(): void
    {
        $emptyCertification = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($this->student)->for($emptyCertification)->learning()->create();

        $progress = app(ShowEnrollmentAction::class)($enrollment)['progress'];

        $this->assertSame(0, $progress->sectionsTotal);
        $this->assertSame(0, $progress->chaptersTotal);
        $this->assertSame(0, $progress->partsTotal);
        $this->assertSame(0.0, $progress->sectionCompletionRatio);
        $this->assertSame(0.0, $progress->chapterCompletionRatio);
        $this->assertSame(0.0, $progress->partCompletionRatio);
        $this->assertSame(0.0, $progress->overallCompletionRatio);
    }

    public function test_student_dashboard_shows_section_ratio_for_each_enrollment(): void
    {
        $this->markRead('s1', 's2', 's3', 's5', 's6');
        $emptyCertification = Certification::factory()->published()->create();
        $emptyEnrollment = Enrollment::factory()->for($this->student)->for($emptyCertification)->learning()->create();

        $cards = app(FetchStudentDashboardAction::class)($this->student)->enrollmentCards
            ->keyBy('enrollmentId');

        $this->assertSame(0.5, $cards[$this->enrollment->id]->progressRatio);
        $this->assertSame(0.0, $cards[$emptyEnrollment->id]->progressRatio);
    }

    public function test_student_dashboard_does_not_mix_progress_of_another_enrollment(): void
    {
        // 他の受講生が同じ資格の Section を読んでも、自分の進捗には入らない
        $other = Enrollment::factory()
            ->for(User::factory()->student()->inProgress()->create())
            ->for($this->enrollment->certification)
            ->learning()
            ->create();
        SectionProgress::factory()->forEnrollment($other)->forSection($this->sections['s1'])->create();
        $this->markRead('s4');

        $cards = app(FetchStudentDashboardAction::class)($this->student)->enrollmentCards
            ->keyBy('enrollmentId');

        $this->assertSame(0.25, $cards[$this->enrollment->id]->progressRatio);
    }

    public function test_part_page_counts_read_sections_for_each_chapter(): void
    {
        $this->markRead('s1', 's2', 's3', 's5');

        $data = app(ShowPartAction::class)($this->partA, $this->student);

        // 非公開の s3 は数えない。読了が 0 件の Chapter はキー自体が無い。非公開の Chapter A4 は一覧に出ない
        $this->assertSame([(string) $this->chapters['A1']->id => 2], $data['completedByChapter']);
        $this->assertSame(
            [$this->chapters['A1']->id, $this->chapters['A2']->id, $this->chapters['A3']->id],
            $data['chapters']->pluck('id')->all(),
        );
    }

    public function test_part_page_returns_empty_counts_when_nothing_is_read(): void
    {
        $data = app(ShowPartAction::class)($this->partA, $this->student);

        $this->assertSame([], $data['completedByChapter']);
    }

    private function markRead(string ...$keys): void
    {
        foreach ($keys as $key) {
            SectionProgress::factory()
                ->forEnrollment($this->enrollment)
                ->forSection($this->sections[$key])
                ->create();
        }
    }

    /**
     * s1, s2 を読了(+ 数えない s3 / s5 / s6 も読了)したときの値。
     */
    private function assertProgressOnTheWay(?ProgressSummary $progress): void
    {
        $this->assertNotNull($progress);
        $this->assertSame(4, $progress->sectionsTotal);
        $this->assertSame(2, $progress->sectionsCompleted);
        $this->assertSame(0.5, $progress->sectionCompletionRatio);
        $this->assertSame(4, $progress->chaptersTotal);
        $this->assertSame(1, $progress->chaptersCompleted);
        $this->assertSame(0.25, $progress->chapterCompletionRatio);
        $this->assertSame(2, $progress->partsTotal);
        $this->assertSame(0, $progress->partsCompleted);
        $this->assertSame(0.0, $progress->partCompletionRatio);
        $this->assertSame(0.5, $progress->overallCompletionRatio);
    }
}
