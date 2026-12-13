<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\FetchAvailabilityAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class FetchAvailabilityActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_hourly_slots_and_excludes_booked_slot(): void
    {
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->inProgress()->create();
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $monday = now()->startOfDay()->next(Carbon::MONDAY);
        Meeting::factory()->reserved()->forCoach($coach)->forEnrollment($enrollment)->create([
            'scheduled_at' => $monday->copy()->setTime(10, 0),
        ]);

        $slots = app(FetchAvailabilityAction::class)($enrollment, $monday);

        // 9:00〜12:00 の 3 枠のうち、予約済みの 10:00 を除いた 2 枠
        $this->assertSame(
            ['09:00', '11:00'],
            $slots->map(fn (array $slot) => $slot['slot_start']->format('H:i'))->all(),
        );
        $this->assertSame(1, $slots->first()['available_coach_count']);
    }
}
