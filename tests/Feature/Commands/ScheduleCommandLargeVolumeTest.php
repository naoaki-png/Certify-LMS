<?php

declare(strict_types=1);

namespace Tests\Feature\Commands;

use App\Enums\EnrollmentStatus;
use App\Enums\MeetingStatus;
use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 定期実行コマンドが、1,000 件以上の対象を取りこぼしなく全件処理することを検証する。
 *
 * ScheduleCommandChunkTest は「1 チャンク(100 件)を少し超える件数」で取りこぼしを確かめる。
 * こちらは、対象がチャンクの 10 倍以上(複数回のチャンクをまたぐ)でも、
 * ・処理が完走し、対象の全件が状態遷移する
 * ・対象外のレコードは変わらない
 * ・出力(処理件数の表示)が、処理した件数と一致する
 * ことを確認する。メモリ使用量は実行環境に依存するため、数値では判定しない。
 */
class ScheduleCommandLargeVolumeTest extends TestCase
{
    use RefreshDatabase;

    private const COUNT = 1050;

    public function test_graduate_expired_users_processes_over_one_thousand_records(): void
    {
        $plan = Plan::factory()->published()->create();
        User::factory()->inProgress()->withPlan($plan)->count(self::COUNT)->create([
            'plan_expires_at' => now()->subDay(),
        ]);
        $notExpired = User::factory()->inProgress()->withPlan($plan)->count(3)->create([
            'plan_expires_at' => now()->addDay(),
        ]);

        $this->artisan('users:graduate-expired')
            ->assertExitCode(0)
            ->expectsOutputToContain('Graduated '.self::COUNT.' expired users.');

        $this->assertSame(self::COUNT, User::query()->where('status', UserStatus::Graduated->value)->count());
        $this->assertSame(
            3,
            User::query()->whereIn('id', $notExpired->pluck('id'))->where('status', UserStatus::InProgress->value)->count(),
        );
    }

    public function test_fail_expired_enrollments_processes_over_one_thousand_records(): void
    {
        Enrollment::factory()->learning()->count(self::COUNT)->create([
            'exam_date' => now()->subDay()->toDateString(),
        ]);
        $notExpired = Enrollment::factory()->learning()->count(3)->create([
            'exam_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->artisan('enrollments:fail-expired')
            ->assertExitCode(0)
            ->expectsOutputToContain('Failed '.self::COUNT.' expired enrollments.');

        $this->assertSame(self::COUNT, Enrollment::query()->where('status', EnrollmentStatus::Failed->value)->count());
        $this->assertSame(
            3,
            Enrollment::query()->whereIn('id', $notExpired->pluck('id'))->where('status', EnrollmentStatus::Learning->value)->count(),
        );
    }

    public function test_auto_complete_meetings_processes_over_one_thousand_records(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->learning()->for($student, 'user')->create();

        // UNIQUE(coach_id, scheduled_at) 回避のため、全件を別々の過去時刻(いずれも 60 分超過)に置く。
        $base = now()->copy()->startOfHour()->subHours(2);
        for ($i = 0; $i < self::COUNT; $i++) {
            Meeting::factory()->reserved()
                ->forCoach($coach)
                ->forStudent($student)
                ->forEnrollment($enrollment)
                ->create(['scheduled_at' => $base->copy()->subHours($i)]);
        }

        // 終了から 60 分を過ぎていない面談は、対象外で変わらない。
        $notOver = Meeting::factory()->reserved()
            ->forCoach($coach)
            ->forStudent($student)
            ->forEnrollment($enrollment)
            ->create(['scheduled_at' => now()->copy()->addDays(3)->startOfHour()]);

        $this->artisan('meetings:auto-complete')
            ->assertExitCode(0)
            ->expectsOutputToContain('自動完了した面談を '.self::COUNT.' 件処理しました。');

        $this->assertSame(self::COUNT, Meeting::query()->where('status', MeetingStatus::Completed->value)->count());
        $this->assertSame(MeetingStatus::Reserved, $notOver->fresh()->status);
    }
}
