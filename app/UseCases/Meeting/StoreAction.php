<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\MeetingQuota\InsufficientMeetingQuotaException;
use App\Exceptions\Mentoring\MeetingNoAvailableCoachException;
use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\Services\CoachMeetingLoadService;
use App\Services\GoogleCalendar\GoogleCalendarService;
use App\Services\MeetingAvailabilityService;
use App\Services\MeetingQuotaService;
use App\Services\Notification\NotificationService;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 受講生の面談予約ユースケース。
 *
 * トランザクション内で、残面談回数の確認 → 空き枠の検証 → 空いているコーチのうち過去実績が最少のコーチを割当
 * → reserved で作成 → 面談回数を 1 回消費、までを行う。
 * 同時刻の取り合いは (coach_id, scheduled_at) の UNIQUE 違反として検知し、空きコーチ無しの例外に変換する。
 * 担当コーチへの通知は、トランザクションが確定した後に行う(通知に失敗しても予約は取り消さない)。
 * Google カレンダーと連携済みのコーチは、Google の予定と重なる時刻を空きとみなさない。Google の予定は
 * トランザクションの前に取得し、コーチのカレンダーへの予定の登録は確定した後に行う(失敗しても予約は取り消さない)。
 */
final class StoreAction
{
    public function __construct(
        private readonly MeetingAvailabilityService $availabilityService,
        private readonly CoachMeetingLoadService $coachLoadService,
        private readonly MeetingQuotaService $quotaService,
        private readonly ConsumeQuotaAction $consumeAction,
        private readonly NotificationService $notifications,
        private readonly GoogleCalendarService $googleCalendar,
    ) {}

    /**
     * @param array{scheduled_at: string, topic?: ?string} $validated Meeting/StoreRequest::rules() で検証済
     *
     * @throws InsufficientMeetingQuotaException 残面談回数が 0
     * @throws MeetingNoAvailableCoachException 空いているコーチがいない、または同時刻に先を越された
     */
    public function __invoke(Enrollment $enrollment, array $validated): Meeting
    {
        $scheduledAt = Carbon::parse($validated['scheduled_at']);
        $topic = $validated['topic'] ?? null;
        $student = $enrollment->user;

        // Google との通信はトランザクションの外で済ませる(応答待ちの間、行ロックを持ち続けないため)
        $busyByCoach = $this->availabilityService->busyRangesForCertification($enrollment->certification, $scheduledAt);

        $meeting = DB::transaction(function () use ($enrollment, $student, $scheduledAt, $topic, $busyByCoach) {
            if ($this->quotaService->remaining($student) < 1) {
                throw new InsufficientMeetingQuotaException;
            }

            $this->availabilityService->validateSlot($enrollment->certification, $scheduledAt, $busyByCoach);

            $candidates = $this->findAvailableCoaches($enrollment->certification, $scheduledAt, $busyByCoach);
            if ($candidates->isEmpty()) {
                throw new MeetingNoAvailableCoachException;
            }

            $coach = $this->coachLoadService->leastLoadedCoach($candidates);

            try {
                $meeting = Meeting::create([
                    'enrollment_id' => $enrollment->id,
                    'coach_id' => $coach->id,
                    'student_id' => $student->id,
                    'scheduled_at' => $scheduledAt,
                    'status' => MeetingStatus::Reserved->value,
                    'topic' => $topic,
                    'meeting_url_snapshot' => $coach->meeting_url,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // 同時刻に他受講生が先行予約した race condition: UNIQUE(coach_id, scheduled_at) で弾かれた
                throw new MeetingNoAvailableCoachException($e);
            }

            $transaction = ($this->consumeAction)($student, $meeting->id);
            $meeting->update(['meeting_quota_transaction_id' => $transaction->id]);

            return $meeting->fresh();
        });

        // 予約のトランザクションが確定した後に、コーチの Google カレンダーへ登録し、担当コーチへ通知する。
        $this->googleCalendar->registerMeeting($meeting);
        $this->notifications->meetingReserved($meeting);

        return $meeting;
    }

    /**
     * 担当コーチ集合のうち、(1) 当該時刻に有効な availability 枠があり、
     * (2) 当該時刻に Meeting を持たない(キャンセル済みも含む)、(3) Google の予定と重ならないコーチ集合を返す。
     *
     * @param array<string, list<array{start: Carbon, end: Carbon}>> $busyByCoach coach_id → Google の埋まり
     *
     * @return Collection<int, User>
     */
    private function findAvailableCoaches(Certification $certification, Carbon $scheduledAt, array $busyByCoach): Collection
    {
        $time = $scheduledAt->format('H:i:s');

        return $certification->coaches()
            ->whereHas('coachAvailabilities', function ($q) use ($scheduledAt, $time) {
                $q->where('day_of_week', $scheduledAt->dayOfWeek)
                    ->where('is_active', true)
                    ->where('start_time', '<=', $time)
                    ->where('end_time', '>', $time);
            })
            ->whereDoesntHave('meetingsAsCoach', function ($q) use ($scheduledAt) {
                $q->where('scheduled_at', $scheduledAt);
            })
            ->get()
            ->reject(fn (User $coach) => MeetingAvailabilityService::overlapsBusy(
                $busyByCoach[$coach->id] ?? [],
                $scheduledAt,
                $scheduledAt->copy()->addHour(),
            ))
            ->values();
    }
}
