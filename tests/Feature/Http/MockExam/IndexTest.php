<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MockExam;

use App\Models\Certification;
use App\Models\MockExam;
use App\Models\MockExamQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 模試マスタ一覧 (`admin.mock-exams.index`) の表示内容・並び順・絞り込み。
 */
class IndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_shows_certification_updater_and_question_count_for_each_row(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create(['name' => '基本情報技術者']);
        $updater = User::factory()->admin()->create(['name' => '更新 太郎']);
        $deletedUpdater = User::factory()->admin()->create();
        $deletedUpdater->delete();
        $withQuestions = MockExam::factory()->forCertification($certification)->create([
            'title' => '第 1 回',
            'order' => 1,
            'updated_by_user_id' => $updater->id,
        ]);
        MockExamQuestion::factory()->count(3)->forMockExam($withQuestions)->create();
        MockExam::factory()->forCertification($certification)->create([
            'title' => '第 2 回',
            'order' => 2,
            'updated_by_user_id' => $deletedUpdater->id,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.mock-exams.index'));

        $response->assertOk();
        $response->assertSeeTextInOrder([
            '第 1 回', '基本情報技術者', '3', '60%', '更新 太郎',
            '第 2 回', '基本情報技術者', '0', '60%', '—',
        ]);
        $this->assertSame(
            [3, 0],
            $response->viewData('mockExams')->pluck('mock_exam_questions_count')->all(),
        );
    }

    public function test_index_is_sorted_by_order_then_latest_update(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        $create = fn (string $title, int $order, int $daysAgo) => MockExam::factory()
            ->forCertification($certification)
            ->create(['title' => $title, 'order' => $order, 'updated_at' => now()->subDays($daysAgo)]);
        $create('C', 2, 0);
        $create('B', 1, 5);
        $create('A', 1, 1);

        $response = $this->actingAs($admin)->get(route('admin.mock-exams.index'));

        $this->assertSame(['A', 'B', 'C'], $response->viewData('mockExams')->pluck('title')->all());
    }

    public function test_index_filters_by_keyword_and_publication_status(): void
    {
        $admin = User::factory()->admin()->create();
        $certification = Certification::factory()->published()->create();
        MockExam::factory()->published()->forCertification($certification)->create(['title' => '午前 公開']);
        MockExam::factory()->draft()->forCertification($certification)->create(['title' => '午前 下書き']);
        MockExam::factory()->published()->forCertification($certification)->create(['title' => '午後 公開']);

        $response = $this->actingAs($admin)->get(route('admin.mock-exams.index', [
            'keyword' => '午前',
            'is_published' => '1',
        ]));

        $this->assertSame(['午前 公開'], $response->viewData('mockExams')->pluck('title')->all());
    }

    public function test_coach_sees_only_mock_exams_of_assigned_certifications(): void
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $assigned = Certification::factory()->published()->create();
        $assigned->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        MockExam::factory()->forCertification($assigned)->create(['title' => '担当']);
        MockExam::factory()->create(['title' => '担当外']);

        $response = $this->actingAs($coach)->get(route('admin.mock-exams.index'));

        $this->assertSame(['担当'], $response->viewData('mockExams')->pluck('title')->all());
    }
}
