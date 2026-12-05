<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\LearningSession;
use App\Models\User;
use App\UseCases\Dashboard\FetchCoachDashboardAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * コーチダッシュボードの担当受講生一覧(取得 + 一覧カードの描画)のクエリ数と表示内容のテスト。
 *
 * - クエリ数は、担当受講生の人数に依らず一定であること(N+1 が無いこと)
 * - 最適化の前後で、表示対象・表示内容(氏名 / 資格名 / ターム / 状態 / 最終活動日時)が変わらないこと
 *   (明示的なソートが無く取得順序は保証されないため、並び順は検証しない)
 */
class CoachAssignedStudentsListTest extends TestCase
{
    use RefreshDatabase;

    public function test_query_count_does_not_grow_with_number_of_assigned_students(): void
    {
        $few = $this->countQueriesFor(3);
        $many = $this->countQueriesFor(30);

        $this->assertSame($few, $many, "担当受講生 3 人: {$few} 本 / 30 人: {$many} 本(人数に依らず一定であること)");
    }

    public function test_list_shows_name_certification_term_status_and_last_activity(): void
    {
        [$coach, $certification] = $this->buildCoachWithCertification();

        $active = Enrollment::factory()->for($certification)->learning()->create();
        $older = now()->subDays(5)->startOfSecond();
        $newer = now()->subDay()->startOfSecond();
        $this->createSession($active, $older);
        $this->createSession($active, $newer);

        $noActivity = Enrollment::factory()->for($certification)->state(['status' => EnrollmentStatus::Passed->value])->create();

        $viewModel = app(FetchCoachDashboardAction::class)($coach);
        $html = $this->renderList($viewModel->assignedEnrollments);

        foreach ([$active, $noActivity] as $enrollment) {
            $this->assertStringContainsString($enrollment->user->name, $html);
            $this->assertStringContainsString($certification->name, $html);
            $this->assertStringContainsString($enrollment->current_term->label(), $html);
            $this->assertStringContainsString($enrollment->status->label(), $html);
        }

        $byId = $viewModel->assignedEnrollments->keyBy('id');
        $this->assertTrue(Carbon::parse((string) $byId[$active->id]->last_activity_at)->equalTo($newer));
        $this->assertNull($byId[$noActivity->id]->last_activity_at);
        $this->assertStringContainsString('記録なし', $html);
    }

    /**
     * 担当受講生が $count 人のときの、一覧の取得と描画で実行されるクエリ数を返す。
     */
    private function countQueriesFor(int $count): int
    {
        [$coach, $certification] = $this->buildCoachWithCertification();

        Enrollment::factory()->for($certification)->learning()->count($count)->create()
            ->each(fn (Enrollment $enrollment) => $this->createSession($enrollment, now()->subDay()));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $viewModel = app(FetchCoachDashboardAction::class)($coach);
        $this->renderList($viewModel->assignedEnrollments);

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }

    /**
     * @return array{0: User, 1: Certification}
     */
    private function buildCoachWithCertification(): array
    {
        $coach = User::factory()->coach()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);

        return [$coach, $certification];
    }

    private function createSession(Enrollment $enrollment, Carbon $startedAt): void
    {
        LearningSession::factory()
            ->forEnrollment($enrollment)
            ->forUser($enrollment->user)
            ->closed()
            ->startedOn($startedAt)
            ->create();
    }

    private function renderList(mixed $enrollments): string
    {
        return view('dashboard._partials.coach.assigned-students-list', [
            'enrollments' => $enrollments,
        ])->render();
    }
}
