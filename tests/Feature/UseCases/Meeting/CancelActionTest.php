<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingAlreadyStartedException;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\CancelAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CancelActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancels_refunds_quota_to_student_and_notifies_counterpart(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 5]);
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        // コーチがキャンセルしても、返却先は受講生、通知先は相手方(受講生)
        $result = app(CancelAction::class)($meeting, $coach);

        $this->assertSame(MeetingStatus::Canceled, $result->status);
        $this->assertSame($coach->id, $result->canceled_by_user_id);
        $this->assertNotNull($result->canceled_at);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $student->id,
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
            'amount' => 1,
        ]);
        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame(0, $coach->notifications()->count());
    }

    public function test_rejects_meeting_that_is_not_reserved(): void
    {
        $meeting = Meeting::factory()->completed()->create();

        $this->expectException(MeetingStatusTransitionException::class);

        app(CancelAction::class)($meeting, $meeting->student);
    }

    public function test_rejects_meeting_that_has_already_started_without_refund(): void
    {
        $meeting = Meeting::factory()->reserved()->create([
            'scheduled_at' => now()->subHour()->startOfHour(),
        ]);

        try {
            app(CancelAction::class)($meeting, $meeting->student);
            $this->fail('MeetingAlreadyStartedException が投げられなかった');
        } catch (MeetingAlreadyStartedException) {
            // 期待どおり
        }

        $this->assertSame(MeetingStatus::Reserved, $meeting->fresh()->status);
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'related_meeting_id' => $meeting->id,
            'type' => MeetingQuotaTransactionType::Refunded->value,
        ]);
    }
}
