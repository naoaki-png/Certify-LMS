<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleCalendarReauthorizationRequiredException;
use App\Jobs\SendBusinessNotification;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Notifications\GoogleCalendarReconnectRequired;
use App\Services\Contracts\GoogleCalendarClientContract;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarEvent;
use App\Services\GoogleCalendar\GoogleToken;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 面談の空き枠・予約・キャンセルと Google カレンダー連携(S-A-01)。Google には Fake を使う。
 */
#[Group('external')]
class GoogleCalendarMeetingTest extends TestCase
{
    use RefreshDatabase;

    private FakeGoogleCalendarClient $google;

    private User $student;

    private Certification $certification;

    private Enrollment $enrollment;

    private Carbon $monday;

    protected function setUp(): void
    {
        parent::setUp();

        // 月曜 10:30〜11:15 が Google の予定で埋まっている(10:00 と 11:00 の枠に重なる)
        $this->google = new FakeGoogleCalendarClient([['10:30', '11:15']]);
        $this->app->instance(GoogleCalendarClientContract::class, $this->google);

        $this->student = User::factory()->student()->inProgress()->create(['name' => '受講生次郎', 'max_meetings' => 3]);
        $this->certification = Certification::factory()->published()->create(['name' => '基本情報技術者']);
        $this->enrollment = Enrollment::factory()
            ->for($this->student, 'user')
            ->for($this->certification)
            ->learning()
            ->create();
        $this->monday = now()->startOfDay()->next(Carbon::MONDAY);
    }

    public function test_availability_excludes_slots_overlapping_google_events_of_connected_coach(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();

        $response = $this->fetchSlots();

        // 09:00〜12:00 の 3 枠のうち、10:00(10:30〜に重なる)と 11:00(〜11:15 に重なる)が外れる
        $response->assertOk();
        $this->assertSame(['09:00'], $this->slotTimes($response));
    }

    public function test_availability_is_unchanged_for_coach_without_google_connection(): void
    {
        $this->createAssignedCoach();

        $response = $this->fetchSlots();

        $this->assertSame(['09:00', '10:00', '11:00'], $this->slotTimes($response));
    }

    public function test_slot_touching_google_event_boundary_is_still_available(): void
    {
        $this->google->dailyBusy = [['10:00', '11:00']];
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();

        $response = $this->fetchSlots();

        // 予定は 10:00〜11:00。09:00〜10:00 と 11:00〜12:00 は端が接しているだけなので空き
        $this->assertSame(['09:00', '11:00'], $this->slotTimes($response));
    }

    public function test_availability_counts_only_coaches_free_on_google(): void
    {
        $connected = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($connected)->create();
        $this->createAssignedCoach();

        $response = $this->fetchSlots();

        $counts = collect($response->json('slots'))
            ->mapWithKeys(fn (array $slot) => [Carbon::parse($slot['slot_start'])->format('H:i') => $slot['available_coach_count']])
            ->all();
        $this->assertSame(['09:00' => 2, '10:00' => 1, '11:00' => 1], $counts);
    }

    public function test_availability_falls_back_when_google_request_fails(): void
    {
        $coach = $this->createAssignedCoach();
        $credential = GoogleCredential::factory()->forCoach($coach)->create();
        $this->google->failWith = new GoogleCalendarException('timeout');

        $response = $this->fetchSlots();

        // 通信に失敗したコーチは未連携と同じ判定。連携は残る
        $response->assertOk();
        $this->assertSame(['09:00', '10:00', '11:00'], $this->slotTimes($response));
        $this->assertModelExists($credential);
    }

    public function test_reauthorization_failure_disconnects_and_asks_coach_to_reconnect(): void
    {
        Queue::fake();
        $coach = $this->createAssignedCoach();
        $credential = GoogleCredential::factory()->forCoach($coach)->create();
        $this->google->failWith = new GoogleCalendarReauthorizationRequiredException('invalid_grant');

        $response = $this->fetchSlots();

        $this->assertSame(['09:00', '10:00', '11:00'], $this->slotTimes($response));
        $this->assertModelMissing($credential);
        Queue::assertPushed(SendBusinessNotification::class, function (SendBusinessNotification $job) use ($coach) {
            return $job->notification instanceof GoogleCalendarReconnectRequired
                && $job->recipient->is($coach);
        });
    }

    public function test_reserve_assigns_coach_free_on_google(): void
    {
        // Arrange: 実績の少ないコーチが優先されるので、Google で埋まっている側を実績 0 にしておく
        $busy = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($busy)->create();
        $free = $this->createAssignedCoach();
        Meeting::factory()->completed()->forCoach($free)->create(['scheduled_at' => now()->subDays(3)->startOfHour()]);

        $response = $this->reserve($this->monday->copy()->setTime(10, 0));

        $response->assertSessionHas('success');
        $this->assertDatabaseHas('meetings', ['student_id' => $this->student->id, 'coach_id' => $free->id]);
    }

    public function test_reserve_rejects_slot_when_only_coach_is_busy_on_google(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();

        $response = $this->reserve($this->monday->copy()->setTime(10, 0));

        $response->assertSessionHas('error');
        $this->assertSame(0, Meeting::query()->where('student_id', $this->student->id)->count());
    }

    public function test_reserve_registers_event_on_coach_calendar_and_keeps_event_id(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();

        $response = $this->reserve($this->monday->copy()->setTime(9, 0));

        $response->assertSessionHas('success');
        $meeting = Meeting::query()->where('student_id', $this->student->id)->sole();
        $this->assertCount(1, $this->google->createdEvents);
        $this->assertSame(array_key_first($this->google->createdEvents), $meeting->google_event_id);

        /** @var GoogleCalendarEvent $event */
        $event = $this->google->createdEvents[$meeting->google_event_id];
        $this->assertSame('面談: 受講生次郎(基本情報技術者)', $event->summary);
        $this->assertStringContainsString('相談したい', $event->description);
        $this->assertStringContainsString('https://meet.example.com/coach-room', $event->description);
        $this->assertSame('https://meet.example.com/coach-room', $event->location);
        $this->assertTrue($event->start->equalTo($meeting->scheduled_at));
        $this->assertTrue($event->end->equalTo($meeting->scheduled_at->copy()->addHour()));
    }

    public function test_reserve_does_not_register_event_for_coach_without_google_connection(): void
    {
        $this->createAssignedCoach();

        $this->reserve($this->monday->copy()->setTime(9, 0))->assertSessionHas('success');

        $this->assertSame([], $this->google->createdEvents);
        $this->assertNull(Meeting::query()->where('student_id', $this->student->id)->sole()->google_event_id);
    }

    public function test_reserve_succeeds_even_if_event_registration_fails(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();
        // 空き判定の取得は成功させ、予定の登録だけ失敗させる
        $this->app->instance(GoogleCalendarClientContract::class, new class($this->google) extends ForwardingClient
        {
            public function createEvent(GoogleCredential $credential, GoogleCalendarEvent $event): string
            {
                throw new GoogleCalendarException('500');
            }
        });

        $response = $this->reserve($this->monday->copy()->setTime(9, 0));

        $response->assertSessionHas('success');
        $meeting = Meeting::query()->where('student_id', $this->student->id)->sole();
        $this->assertSame(MeetingStatus::Reserved, $meeting->status);
        $this->assertNull($meeting->google_event_id);
    }

    public function test_reserve_talks_to_google_outside_db_transaction(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();
        $levels = new \ArrayObject;
        $this->app->instance(GoogleCalendarClientContract::class, new class($this->google, $levels) extends ForwardingClient
        {
            public function __construct(GoogleCalendarClientContract $inner, private readonly \ArrayObject $levels)
            {
                parent::__construct($inner);
            }

            public function busyRanges(GoogleCredential $credential, Carbon $from, Carbon $to): array
            {
                $this->levels[] = DB::transactionLevel();

                return parent::busyRanges($credential, $from, $to);
            }

            public function createEvent(GoogleCredential $credential, GoogleCalendarEvent $event): string
            {
                $this->levels[] = DB::transactionLevel();

                return parent::createEvent($credential, $event);
            }
        });
        // RefreshDatabase がテスト全体を 1 段のトランザクションで包むので、それより深くならないことを確かめる
        $base = DB::transactionLevel();

        $this->reserve($this->monday->copy()->setTime(9, 0))->assertSessionHas('success');

        $this->assertNotEmpty($levels);
        foreach ($levels as $level) {
            $this->assertSame($base, $level);
        }
    }

    public function test_cancel_deletes_registered_event(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();
        $meeting = $this->bookedMeeting($coach, 'evt-123');

        $response = $this->actingAs($this->student)->post(route('meetings.cancel', $meeting));

        $response->assertSessionHas('success');
        $this->assertSame(['evt-123'], $this->google->deletedEventIds);
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }

    public function test_cancel_succeeds_even_if_event_deletion_fails(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();
        $meeting = $this->bookedMeeting($coach, 'evt-123');
        $this->google->failWith = new GoogleCalendarException('timeout');

        $response = $this->actingAs($this->student)->post(route('meetings.cancel', $meeting));

        $response->assertSessionHas('success');
        $this->assertSame(MeetingStatus::Canceled, $meeting->fresh()->status);
    }

    public function test_cancel_does_nothing_on_google_when_no_event_was_registered(): void
    {
        $coach = $this->createAssignedCoach();
        GoogleCredential::factory()->forCoach($coach)->create();
        $meeting = $this->bookedMeeting($coach, null);

        $this->actingAs($this->student)->post(route('meetings.cancel', $meeting))->assertSessionHas('success');

        $this->assertSame([], $this->google->deletedEventIds);
    }

    public function test_cancel_after_disconnect_does_not_touch_google(): void
    {
        $coach = $this->createAssignedCoach();
        $meeting = $this->bookedMeeting($coach, 'evt-123');

        $this->actingAs($this->student)->post(route('meetings.cancel', $meeting))->assertSessionHas('success');

        $this->assertSame([], $this->google->deletedEventIds);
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
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '12:00:00')->create();

        return $coach;
    }

    private function bookedMeeting(User $coach, ?string $eventId): Meeting
    {
        return Meeting::factory()->reserved()->forCoach($coach)->forStudent($this->student)->create([
            'enrollment_id' => $this->enrollment->id,
            'scheduled_at' => $this->monday->copy()->setTime(9, 0),
            'google_event_id' => $eventId,
        ]);
    }

    private function fetchSlots(): TestResponse
    {
        return $this->actingAs($this->student)->getJson(
            route('meetings.availability', $this->enrollment).'?date='.$this->monday->format('Y-m-d'),
        );
    }

    /** @return list<string> */
    private function slotTimes(TestResponse $response): array
    {
        return collect($response->json('slots'))
            ->map(fn (array $slot) => Carbon::parse($slot['slot_start'])->format('H:i'))
            ->all();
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

/**
 * 一部のメソッドだけ差し替えるための、Fake へそのまま委ねるクライアント。
 */
abstract class ForwardingClient implements GoogleCalendarClientContract
{
    public function __construct(private readonly GoogleCalendarClientContract $inner) {}

    public function authorizationUrl(string $state): string
    {
        return $this->inner->authorizationUrl($state);
    }

    public function exchangeCode(string $code): GoogleToken
    {
        return $this->inner->exchangeCode($code);
    }

    public function busyRanges(GoogleCredential $credential, Carbon $from, Carbon $to): array
    {
        return $this->inner->busyRanges($credential, $from, $to);
    }

    public function createEvent(GoogleCredential $credential, GoogleCalendarEvent $event): string
    {
        return $this->inner->createEvent($credential, $event);
    }

    public function deleteEvent(GoogleCredential $credential, string $eventId): void
    {
        $this->inner->deleteEvent($credential, $eventId);
    }
}
