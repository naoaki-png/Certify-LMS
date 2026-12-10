<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * 同一コーチ・同一時刻の二重予約の防止。
 */
class DoubleBookingTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private User $coach;

    private Certification $certification;

    private Enrollment $enrollment;

    private Carbon $scheduledAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $this->certification = Certification::factory()->published()->create();
        $this->coach = $this->createAssignedCoach();
        $this->enrollment = Enrollment::factory()
            ->for($this->student, 'user')
            ->for($this->certification)
            ->learning()
            ->create();
        $this->scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
    }

    public function test_store_rejects_when_other_student_books_same_slot_after_availability_check(): void
    {
        // Arrange: 空きコーチの確認が終わり面談を登録する直前に、別の受講生の予約を割り込ませる
        $rival = User::factory()->student()->inProgress()->create();
        $interrupted = false;
        Meeting::creating(function () use ($rival, &$interrupted): void {
            if ($interrupted) {
                return;
            }
            $interrupted = true;
            $this->bookSlot($this->coach, $rival, $this->scheduledAt);
        });

        // Act
        $response = $this->reserve($this->scheduledAt);

        // Assert
        $this->assertTrue($interrupted);
        $this->assertLessThanOrEqual(
            1,
            Meeting::query()->where('coach_id', $this->coach->id)->where('scheduled_at', $this->scheduledAt)->count(),
            '同じコーチ・同じ時刻の面談は 1 件まで',
        );
        $response->assertRedirect(route('meetings.create', $this->enrollment));
        $response->assertSessionHas('error', '指定された時刻には空きコーチがいません。別の時刻をお選びください。');
        $this->assertSame(0, Meeting::query()->where('student_id', $this->student->id)->count());
        $this->assertSame(0, MeetingQuotaTransaction::query()
            ->where('user_id', $this->student->id)
            ->where('type', MeetingQuotaTransactionType::Consumed->value)
            ->count());
        $this->assertSame(3, app(MeetingQuotaService::class)->remaining($this->student));
    }

    public function test_store_allows_same_coach_at_different_time(): void
    {
        $this->bookSlot($this->coach, User::factory()->student()->create(), $this->scheduledAt);

        $response = $this->reserve($this->scheduledAt->copy()->addHour());

        $response->assertSessionHas('success');
        $this->assertSame(2, Meeting::query()->where('coach_id', $this->coach->id)->count());
    }

    public function test_store_allows_different_coach_at_same_time(): void
    {
        $otherCoach = $this->createAssignedCoach();
        $this->bookSlot($this->coach, User::factory()->student()->create(), $this->scheduledAt);

        $response = $this->reserve($this->scheduledAt);

        $response->assertSessionHas('success');
        $this->assertDatabaseHas('meetings', [
            'student_id' => $this->student->id,
            'coach_id' => $otherCoach->id,
        ]);
    }

    public function test_store_assigns_other_coach_when_slot_has_canceled_meeting(): void
    {
        // Arrange: 実績の少ないコーチが優先されるので、空いている側のコーチに実績を持たせておく
        $otherCoach = $this->createAssignedCoach();
        Meeting::factory()->completed()->forCoach($otherCoach)->create([
            'scheduled_at' => now()->subDays(3)->startOfHour(),
        ]);
        Meeting::factory()->canceled()->forCoach($this->coach)->create([
            'scheduled_at' => $this->scheduledAt,
        ]);

        $response = $this->reserve($this->scheduledAt);

        $response->assertSessionHas('success');
        $this->assertDatabaseHas('meetings', [
            'student_id' => $this->student->id,
            'coach_id' => $otherCoach->id,
        ]);
    }

    private function createAssignedCoach(): User
    {
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $this->certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        return $coach;
    }

    private function bookSlot(User $coach, User $student, Carbon $scheduledAt): Meeting
    {
        return Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => $scheduledAt,
        ]);
    }

    private function reserve(Carbon $scheduledAt): TestResponse
    {
        return $this->actingAs($this->student)
            ->from(route('meetings.create', $this->enrollment))
            ->post(route('meetings.store', $this->enrollment), [
                'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                'topic' => '相談したい',
            ]);
    }
}
