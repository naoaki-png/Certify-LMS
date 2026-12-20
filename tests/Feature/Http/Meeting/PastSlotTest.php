<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * 面談予約で、すでに過ぎた時刻の枠を選べないこと(#83)。
 */
class PastSlotTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        // 月曜 10:30。コーチの枠は月曜 9:00〜13:00(9 時・10 時の枠は過ぎている)
        Carbon::setTestNow('2026-06-01 10:30:00');

        $this->student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create([
            'meeting_url' => 'https://meet.example.com/coach-room',
        ]);
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => User::factory()->admin()->create()->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '13:00:00')->create();
        $this->enrollment = Enrollment::factory()
            ->for($this->student, 'user')
            ->for($certification)
            ->learning()
            ->create();
    }

    public function test_availability_hides_past_slots_of_today(): void
    {
        $this->assertSame(['11:00', '12:00'], $this->availableTimes('2026-06-01'));
    }

    public function test_availability_hides_slot_starting_exactly_now(): void
    {
        Carbon::setTestNow('2026-06-01 11:00:00');

        $this->assertSame(['12:00'], $this->availableTimes('2026-06-01'));
    }

    public function test_availability_is_empty_when_all_slots_of_today_have_passed(): void
    {
        Carbon::setTestNow('2026-06-01 18:00:00');

        $this->assertSame([], $this->availableTimes('2026-06-01'));
    }

    public function test_availability_of_future_date_is_unchanged(): void
    {
        $this->assertSame(['09:00', '10:00', '11:00', '12:00'], $this->availableTimes('2026-06-08'));
    }

    public function test_store_with_past_slot_shows_error_on_create_page(): void
    {
        $response = $this->actingAs($this->student)
            ->from(route('meetings.create', $this->enrollment))
            ->followingRedirects()
            ->post(route('meetings.store', $this->enrollment), [
                'scheduled_at' => '2026-06-01T10:00:00',
                'topic' => '相談したい',
            ]);

        $response->assertOk();
        $response->assertViewIs('meeting.create');
        $response->assertSee('id="scheduled_at-error"', false);
        $response->assertSee('未来の時刻をお選びください。');
        $response->assertSee('相談したい');
        $this->assertDatabaseCount('meetings', 0);
    }

    public function test_store_with_upcoming_slot_of_today_succeeds(): void
    {
        $this->actingAs($this->student)
            ->post(route('meetings.store', $this->enrollment), [
                'scheduled_at' => '2026-06-01T11:00:00',
                'topic' => '相談したい',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('meetings', [
            'enrollment_id' => $this->enrollment->id,
            'scheduled_at' => '2026-06-01 11:00:00',
        ]);
    }

    /**
     * @return list<string> 空き枠の開始時刻(H:i)
     */
    private function availableTimes(string $date): array
    {
        $response = $this->actingAs($this->student)
            ->getJson(route('meetings.availability', $this->enrollment)."?date={$date}")
            ->assertOk();

        return array_map(
            fn (array $slot) => Carbon::parse($slot['slot_start'])->setTimezone(config('app.timezone'))->format('H:i'),
            $response->json('slots'),
        );
    }
}
