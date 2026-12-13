<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\StoreAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class StoreActionTest extends TestCase
{
    use RefreshDatabase;

    private User $coach;

    private Enrollment $enrollment;

    private Carbon $scheduledAt;

    protected function setUp(): void
    {
        parent::setUp();

        $admin = User::factory()->admin()->create();
        $this->coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/room']);
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($this->coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($this->coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();

        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $this->enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();
        $this->scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0); // 次の月曜 10:00(未来)
    }

    public function test_reserves_meeting_consumes_quota_and_notifies_coach(): void
    {
        $meeting = app(StoreAction::class)($this->enrollment, [
            'scheduled_at' => $this->scheduledAt->format('Y-m-d\TH:i:s'),
            'topic' => '学習計画の相談',
        ]);

        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertSame($this->coach->id, $meeting->coach_id);
        $this->assertSame($this->enrollment->user_id, $meeting->student_id);
        $this->assertSame('学習計画の相談', $meeting->topic);
        $this->assertSame('https://meet.example.com/room', $meeting->meeting_url_snapshot);
        $this->assertNotNull($meeting->meeting_quota_transaction_id);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'id' => $meeting->meeting_quota_transaction_id,
            'user_id' => $this->enrollment->user_id,
            'type' => MeetingQuotaTransactionType::Consumed->value,
        ]);
        $this->assertSame(1, $this->coach->notifications()->count());
    }

    public function test_throws_when_no_quota_left_and_creates_nothing(): void
    {
        $this->enrollment->user->update(['max_meetings' => 0]);

        try {
            app(StoreAction::class)($this->enrollment->fresh(), [
                'scheduled_at' => $this->scheduledAt->format('Y-m-d\TH:i:s'),
            ]);
            $this->fail('InsufficientMeetingQuotaException が投げられなかった');
        } catch (InsufficientMeetingQuotaException) {
            // 期待どおり
        }

        $this->assertSame(0, Meeting::query()->count());
        $this->assertSame(0, $this->coach->notifications()->count());
    }

    public function test_throws_when_slot_is_already_booked(): void
    {
        Meeting::factory()->reserved()->forCoach($this->coach)->create(['scheduled_at' => $this->scheduledAt]);

        $this->expectException(MeetingOutOfAvailabilityException::class);

        app(StoreAction::class)($this->enrollment, [
            'scheduled_at' => $this->scheduledAt->format('Y-m-d\TH:i:s'),
        ]);
    }
}
