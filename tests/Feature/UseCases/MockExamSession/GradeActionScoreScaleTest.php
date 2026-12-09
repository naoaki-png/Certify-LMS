<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\MockExamSession;

use App\Models\MockExam;
use App\Models\MockExamAnswer;
use App\Models\MockExamQuestion;
use App\Models\MockExamSession;
use App\UseCases\MockExamSession\GradeAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * B-A-02: 得点率は 0〜100 の百分率(小数第 2 位まで)で保存し、
 * 0〜100 の合格基準点と同じスケールで合否を判定する。
 */
class GradeActionScoreScaleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{int, int, int, string, bool}>
     */
    public static function scoreCases(): array
    {
        // [全問題数, 正解数, 合格基準点, 期待する得点率(文字列), 期待する合否]
        return [
            '5問中5問正解は100.00で合格' => [5, 5, 60, '100.00', true],
            '5問中4問正解は80.00で合格' => [5, 4, 60, '80.00', true],
            '5問中3問正解は60.00で基準点ちょうど合格' => [5, 3, 60, '60.00', true],
            '5問中2問正解は40.00で不合格' => [5, 2, 60, '40.00', false],
            '5問中0問正解は0.00で不合格' => [5, 0, 60, '0.00', false],
            '3問中1問正解は33.33(小数第3位を四捨五入)' => [3, 1, 60, '33.33', false],
            '3問中2問正解は66.67(切り上げ)で基準点66なら合格' => [3, 2, 66, '66.67', true],
            '3問中2問正解は66.67で基準点67なら不合格' => [3, 2, 67, '66.67', false],
            '基準点100は全問正解のときだけ合格' => [4, 4, 100, '100.00', true],
            '基準点100で1問ミスは不合格' => [4, 3, 100, '75.00', false],
        ];
    }

    #[DataProvider('scoreCases')]
    public function test_score_is_percentage_and_pass_is_judged_on_same_scale(
        int $totalQuestions,
        int $correctCount,
        int $passingScore,
        string $expectedScore,
        bool $expectedPass,
    ): void {
        $session = $this->makeSessionWithAnswers($totalQuestions, $correctCount, $passingScore);

        (app(GradeAction::class))($session);

        $session->refresh();
        $this->assertSame($correctCount, $session->total_correct);
        $this->assertSame($expectedScore, (string) $session->score_percentage);
        $this->assertSame($expectedPass, $session->pass);
    }

    public function test_session_with_zero_questions_gets_zero_score_and_fails(): void
    {
        $session = $this->makeSessionWithAnswers(0, 0, 60);

        (app(GradeAction::class))($session);

        $session->refresh();
        $this->assertSame('0.00', (string) $session->score_percentage);
        $this->assertFalse($session->pass);
    }

    /**
     * 全問題を作り、先頭から $correctCount 問を正解、残りを不正解として解答済みにする。
     */
    private function makeSessionWithAnswers(int $totalQuestions, int $correctCount, int $passingScore): MockExamSession
    {
        $mockExam = MockExam::factory()->published()->passingScore($passingScore)->create();

        $questions = collect();
        for ($i = 0; $i < $totalQuestions; $i++) {
            $questions->push(MockExamQuestion::factory()->forMockExam($mockExam)->withOptions(4, 0)->create(['order' => $i]));
        }

        $session = MockExamSession::factory()
            ->forMockExam($mockExam)
            ->inProgress()
            ->create([
                'generated_question_ids' => $questions->pluck('id')->all(),
                'total_questions' => $totalQuestions,
                'passing_score_snapshot' => $passingScore,
            ]);

        foreach ($questions as $index => $question) {
            $selected = $index < $correctCount
                ? $question->options->firstWhere('is_correct', true)
                : $question->options->firstWhere('is_correct', false);

            MockExamAnswer::factory()->create([
                'mock_exam_session_id' => $session->id,
                'mock_exam_question_id' => $question->id,
                'selected_option_id' => $selected->id,
                'selected_option_body' => $selected->body,
                'is_correct' => false,
                'answered_at' => now(),
            ]);
        }

        return $session;
    }
}
