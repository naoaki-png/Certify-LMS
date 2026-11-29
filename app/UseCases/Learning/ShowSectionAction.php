<?php

declare(strict_types=1);

namespace App\UseCases\Learning;

use App\Enums\CertificationStatus;
use App\Enums\ContentStatus;
use App\Models\Section;
use App\Models\SectionProgress;
use App\Models\User;
use App\Services\MarkdownRenderingService;
use App\Services\SectionQuestionScoreService;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * /learning/sections/{section} (5 階層目、Section 詳細) のデータを準備する Action。
 *
 * cascade visibility (Section / Chapter / Part のいずれかが Draft or SoftDelete 済、または資格が公開中でない) を 404 で弾き、
 * Markdown 本文を MarkdownRenderingService::toHtml で HTML 化し、読了状態と前後 Section を併せて返す。
 * 受講中 / 合格の受講登録が無い受講生は 403 (非公開の 404 を優先)。
 */
final class ShowSectionAction
{
    public function __construct(
        private readonly MarkdownRenderingService $markdown,
        private readonly SectionQuestionScoreService $scoreService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(Section $section, User $student): array
    {
        $section->loadMissing('chapter.part.certification');
        $chapter = $section->chapter;
        $part = $chapter?->part;

        if ($section->status !== ContentStatus::Published
            || $chapter === null || $chapter->status !== ContentStatus::Published
            || $part === null || $part->status !== ContentStatus::Published
            || $part->certification?->status !== CertificationStatus::Published) {
            throw new NotFoundHttpException;
        }

        Gate::forUser($student)->authorize('learning.section.view', $section);

        $siblingSections = $chapter->sections()
            ->where('status', ContentStatus::Published->value)
            ->ordered()
            ->get();

        $currentIndex = $siblingSections->search(fn ($s) => $s->id === $section->id);
        $prevSection = $currentIndex !== false && $currentIndex > 0
            ? $siblingSections->get($currentIndex - 1)
            : null;
        $nextSection = $currentIndex !== false && $currentIndex < $siblingSections->count() - 1
            ? $siblingSections->get($currentIndex + 1)
            : null;

        $enrollment = $student->enrollments()
            ->where('certification_id', $part->certification_id)
            ->first();

        $completed = false;
        if ($enrollment !== null) {
            $completed = SectionProgress::query()
                ->where('enrollment_id', $enrollment->id)
                ->where('section_id', $section->id)
                ->exists();
        }

        $hasSectionQuestions = $section->questions()->exists();
        $sectionQuizSummary = $hasSectionQuestions
            ? $this->scoreService->summarize($student, $section)
            : null;

        return [
            'section' => $section,
            'chapter' => $chapter,
            'part' => $part,
            'enrollment' => $enrollment,
            'bodyHtml' => $this->markdown->toHtml($section->body ?? ''),
            'completed' => $completed,
            'prevSection' => $prevSection,
            'nextSection' => $nextSection,
            'hasSectionQuestions' => $hasSectionQuestions,
            'sectionQuizSummary' => $sectionQuizSummary,
        ];
    }
}
