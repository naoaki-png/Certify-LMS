<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Services\Learning\LearningProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class LearningProgressServiceTest extends TestCase
{
    use RefreshDatabase;

    private LearningProgressService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(LearningProgressService::class);
    }

    public function test_summarize_rounds_ratio_to_four_decimal_places(): void
    {
        // 公開 Section 3 件のうち 1 件を読了 → 1/3
        $certification = Certification::factory()->published()->create();
        $chapter = $this->publishedChapter($certification);
        $sections = Section::factory()->forChapter($chapter)->published()->count(3)->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $this->markRead($enrollment, $sections->first());

        $summary = $this->service->summarize($enrollment);

        $this->assertSame(3, $summary->sectionsTotal);
        $this->assertSame(1, $summary->sectionsCompleted);
        $this->assertSame(0.3333, $summary->sectionCompletionRatio);
        $this->assertSame(0.3333, $summary->overallCompletionRatio);
    }

    public function test_summarize_counts_chapter_and_part_only_when_all_published_sections_are_read(): void
    {
        $certification = Certification::factory()->published()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter1 = Chapter::factory()->forPart($part)->published()->create();
        $chapter2 = Chapter::factory()->forPart($part)->published()->create();
        $read = Section::factory()->forChapter($chapter1)->published()->create();
        Section::factory()->forChapter($chapter1)->draft()->create();
        $unread = Section::factory()->forChapter($chapter2)->published()->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $this->markRead($enrollment, $read);

        $before = $this->service->summarize($enrollment);

        // 非公開の Section が未読でも、Chapter 1 は完了。Part は Chapter 2 が残っているので未完了
        $this->assertSame(1, $before->chaptersCompleted);
        $this->assertSame(0.5, $before->chapterCompletionRatio);
        $this->assertSame(0, $before->partsCompleted);

        $this->markRead($enrollment, $unread);
        $after = $this->service->summarize($enrollment);

        $this->assertSame(2, $after->chaptersCompleted);
        $this->assertSame(1, $after->partsCompleted);
        $this->assertSame(1.0, $after->partCompletionRatio);
    }

    public function test_section_ratios_for_returns_empty_array_for_no_enrollments(): void
    {
        $this->assertSame([], $this->service->sectionRatiosFor(new Collection));
    }

    public function test_section_ratios_for_returns_ratio_for_each_enrollment(): void
    {
        $certification = Certification::factory()->published()->create();
        $chapter = $this->publishedChapter($certification);
        $sections = Section::factory()->forChapter($chapter)->published()->count(4)->create();
        $half = Enrollment::factory()->for($certification)->learning()->create();
        $none = Enrollment::factory()->for($certification)->learning()->create();
        $noContents = Enrollment::factory()
            ->for(Certification::factory()->published()->create())
            ->learning()
            ->create();
        $this->markRead($half, $sections[0]);
        $this->markRead($half, $sections[1]);

        $ratios = $this->service->sectionRatiosFor(collect([$half, $none, $noContents]));

        $this->assertSame([
            $half->id => 0.5,
            $none->id => 0.0,
            $noContents->id => 0.0,
        ], $ratios);
    }

    public function test_section_ratios_for_matches_summarize(): void
    {
        // ダッシュボード(まとめて集計)と受講登録詳細(1 件ずつ)で、同じ値になる
        $certification = Certification::factory()->published()->create();
        $chapter = $this->publishedChapter($certification);
        $sections = Section::factory()->forChapter($chapter)->published()->count(3)->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $this->markRead($enrollment, $sections[0]);
        $this->markRead($enrollment, $sections[2]);

        $ratios = $this->service->sectionRatiosFor(collect([$enrollment]));

        $this->assertSame(
            $this->service->summarize($enrollment)->overallCompletionRatio,
            $ratios[$enrollment->id],
        );
    }

    public function test_read_section_counts_by_chapter_returns_empty_array_for_no_chapters(): void
    {
        $enrollment = Enrollment::factory()->learning()->create();

        $this->assertSame([], $this->service->readSectionCountsByChapter($enrollment, collect()));
    }

    public function test_read_section_counts_by_chapter_counts_only_given_chapters_and_own_reads(): void
    {
        $certification = Certification::factory()->published()->create();
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter1 = Chapter::factory()->forPart($part)->published()->create();
        $chapter2 = Chapter::factory()->forPart($part)->published()->create();
        $chapter3 = Chapter::factory()->forPart($part)->published()->create();
        $enrollment = Enrollment::factory()->for($certification)->learning()->create();
        $other = Enrollment::factory()->for($certification)->learning()->create();

        $this->markRead($enrollment, Section::factory()->forChapter($chapter1)->published()->create());
        $this->markRead($enrollment, Section::factory()->forChapter($chapter1)->published()->create());
        $this->markRead($enrollment, Section::factory()->forChapter($chapter1)->draft()->create());
        $this->markRead($other, Section::factory()->forChapter($chapter2)->published()->create());
        $this->markRead($enrollment, Section::factory()->forChapter($chapter3)->published()->create());

        $counts = $this->service->readSectionCountsByChapter(
            $enrollment,
            collect([$chapter1->id, $chapter2->id]),
        );

        // 非公開の Section・他の受講登録の読了・指定していない Chapter 3 は数えない
        $this->assertSame([(string) $chapter1->id => 2], $counts);
    }

    private function publishedChapter(Certification $certification): Chapter
    {
        $part = Part::factory()->forCertification($certification)->published()->create();

        return Chapter::factory()->forPart($part)->published()->create();
    }

    private function markRead(Enrollment $enrollment, Section $section): void
    {
        SectionProgress::factory()->forEnrollment($enrollment)->forSection($section)->create();
    }
}
