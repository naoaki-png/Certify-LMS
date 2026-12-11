<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Dashboard;

use App\Enums\EnrollmentStatus;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\MockExam;
use App\Models\MockExamSession;
use App\Models\User;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Dashboard\FetchAdminDashboardAction;
use App\UseCases\Enrollment\DestroyAction;
use App\UseCases\Enrollment\FailAction;
use App\UseCases\Enrollment\ReceiveCertificateAction;
use App\UseCases\Enrollment\ResumeAction;
use App\UseCases\Enrollment\StoreAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * 受講状態が変わる操作ごとに、管理者ダッシュボードの集計キャッシュが消えて最新の値になることを検証する。
 * 保存時間の設定と、トランザクションの確定前後での消え方も合わせて確認する。
 */
class AdminDashboardCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $student;

    private Certification $certification;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->inProgress()->create();
        $this->student = User::factory()->student()->inProgress()->create();
        $this->certification = Certification::factory()->published()->create();

        // 比較用に、合格 1 件を常に置いておく
        Enrollment::factory()->for($this->certification)->passed()->create();
    }

    public function test_dashboard_is_updated_after_new_enrollment(): void
    {
        $this->assertDashboard(learning: 0, passed: 1, failed: 0, rate: 1.0);

        app(StoreAction::class)($this->student, ['certification_id' => $this->certification->id]);

        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);
    }

    public function test_dashboard_is_updated_after_receiving_certificate(): void
    {
        $enrollment = $this->createEnrollment(EnrollmentStatus::Learning);
        $exam = MockExam::factory()->for($this->certification)->create(['is_published' => true]);
        MockExamSession::factory()->for($enrollment)->for($exam)->create(['pass' => true]);
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);

        app(ReceiveCertificateAction::class)($enrollment);

        $this->assertDashboard(learning: 0, passed: 2, failed: 0, rate: 1.0);
    }

    public function test_dashboard_is_updated_after_fail(): void
    {
        $enrollment = $this->createEnrollment(EnrollmentStatus::Learning);
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);

        app(FailAction::class)($enrollment, $this->admin, null);

        $this->assertDashboard(learning: 0, passed: 1, failed: 1, rate: 0.5);
    }

    public function test_dashboard_is_updated_after_resume(): void
    {
        $enrollment = $this->createEnrollment(EnrollmentStatus::Failed);
        $this->assertDashboard(learning: 0, passed: 1, failed: 1, rate: 0.5);

        app(ResumeAction::class)($enrollment, $this->student);

        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);
    }

    public function test_dashboard_is_updated_after_enrollment_is_deleted(): void
    {
        $enrollment = $this->createEnrollment(EnrollmentStatus::Learning);
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);

        app(DestroyAction::class)($enrollment);

        $this->assertDashboard(learning: 0, passed: 1, failed: 0, rate: 1.0);
    }

    public function test_dashboard_is_updated_after_expired_enrollments_are_failed(): void
    {
        $this->createEnrollment(EnrollmentStatus::Learning, ['exam_date' => now()->subDay()->toDateString()]);
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);

        $this->artisan('enrollments:fail-expired')->assertSuccessful();

        $this->assertDashboard(learning: 0, passed: 1, failed: 1, rate: 0.5);
    }

    public function test_cache_is_kept_until_transaction_is_committed(): void
    {
        $enrollment = $this->createEnrollment(EnrollmentStatus::Learning);
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);

        DB::transaction(function () use ($enrollment): void {
            $this->changeToFailed($enrollment);

            $this->assertCacheExists(true, '確定前にキャッシュを消すと、古い件数で集計し直されることがある');
        });

        $this->assertCacheExists(false, '確定後は、両方のキャッシュが消えているはず');
    }

    public function test_cache_is_kept_when_transaction_is_rolled_back(): void
    {
        $enrollment = $this->createEnrollment(EnrollmentStatus::Learning);
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);

        try {
            DB::transaction(function () use ($enrollment): void {
                $this->changeToFailed($enrollment);

                throw new RuntimeException('途中で失敗');
            });
        } catch (RuntimeException) {
            // 取り消されたことだけを確認したいので、ここでは何もしない
        }

        $this->assertCacheExists(true, '取り消された場合は件数が変わらないので、キャッシュは残るはず');
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);
    }

    public function test_default_ttl_is_five_minutes(): void
    {
        $this->assertSame(300, config('dashboard.admin_cache_ttl_seconds'));
    }

    public function test_dashboard_is_recalculated_after_configured_ttl(): void
    {
        config(['dashboard.admin_cache_ttl_seconds' => 60]);
        $this->freezeTime();
        $this->assertDashboard(learning: 0, passed: 1, failed: 0, rate: 1.0);

        // キャッシュを消す処理を通さずに、データだけを増やす
        $this->createEnrollment(EnrollmentStatus::Learning);

        $this->travel(59)->seconds();
        $this->assertDashboard(learning: 0, passed: 1, failed: 0, rate: 1.0);

        $this->travel(2)->seconds();
        $this->assertDashboard(learning: 1, passed: 1, failed: 0, rate: 0.5);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createEnrollment(EnrollmentStatus $status, array $attributes = []): Enrollment
    {
        return Enrollment::factory()
            ->for($this->student)
            ->for($this->certification)
            ->create(['status' => $status->value, ...$attributes]);
    }

    private function changeToFailed(Enrollment $enrollment): void
    {
        $enrollment->update(['status' => EnrollmentStatus::Failed->value]);
        app(EnrollmentStatusChangeService::class)->recordStatusChange(
            $enrollment,
            EnrollmentStatus::Learning,
            EnrollmentStatus::Failed,
            $this->admin,
        );
    }

    private function assertDashboard(int $learning, int $passed, int $failed, float $rate): void
    {
        $dashboard = app(FetchAdminDashboardAction::class)($this->admin);
        $row = $dashboard->completionRateByCertification->firstWhere('certification_id', $this->certification->id);

        $this->assertSame($learning, $dashboard->kpi['learning_count']);
        $this->assertSame($passed, $dashboard->kpi['passed_count']);
        $this->assertSame($failed, $dashboard->kpi['failed_count']);
        $this->assertSame($rate, $row['completion_rate']);
    }

    private function assertCacheExists(bool $expected, string $message): void
    {
        $this->assertSame($expected, Cache::has(config('dashboard.admin_kpi_cache_key')), $message);
        $this->assertSame($expected, Cache::has(config('dashboard.admin_completion_rate_cache_key')), $message);
    }
}
