<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Mentoring\MeetingOutOfAvailabilityException;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Meeting;
use App\Services\GoogleCalendar\GoogleCalendarService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * 担当コーチ集合の面談可能時間枠を 60 分単位で展開し、空きスロットを集計する Service。
 *
 * 受講生の予約画面が「該当資格の担当コーチ全員の有効枠 Union」を 1 日単位で取得し、
 * 既存予約済時刻 を除外して各スロットの「予約可能なコーチ数」を返す。受講生にコーチ個別は提示せず、
 * 予約確定時にコーチを自動割当する。
 * Google カレンダーと連携済みのコーチは、Google の予定と 1 分でも重なるスロットも除外する(S-A-01)。
 * すでに開始時刻を過ぎたスロットも除外する。
 */
final class MeetingAvailabilityService
{
    public function __construct(
        private readonly GoogleCalendarService $googleCalendar,
    ) {}

    /**
     * 指定 Certification の担当コーチ集合について、指定日 1 日分の 60 分単位空きスロットを返す。
     *
     * 1 リクエストあたり availability 1 クエリ + meetings 1 クエリ で完結させる。
     * $busyByCoach を渡さなければ、連携済みコーチの Google の予定をここで取得する。
     * DB トランザクションの中から呼ぶときは、先に busyRangesForCertification() で取得して渡すこと。
     *
     * @param array<string, list<array{start: Carbon, end: Carbon}>>|null $busyByCoach coach_id → Google の埋まり
     *
     * @return Collection<int, array{slot_start: Carbon, slot_end: Carbon, available_coach_count: int}>
     */
    public function slotsForCertification(Certification $certification, Carbon $date, ?array $busyByCoach = null): Collection
    {
        $dayStart = $date->copy()->startOfDay();
        $dayEnd = $date->copy()->endOfDay();
        $dayOfWeek = $date->dayOfWeek;

        $coaches = $certification->coaches()->get();
        if ($coaches->isEmpty()) {
            return collect();
        }

        $coachIds = $coaches->pluck('id')->all();

        $busyByCoach ??= $this->googleCalendar->busyRangesByCoach($coaches, $dayStart, $dayEnd);

        $availabilities = CoachAvailability::query()
            ->whereIn('coach_id', $coachIds)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_active', true)
            ->get();

        // (coach_id, scheduled_at) UNIQUE は status を問わないため、キャンセル済みの枠も空きとして扱わない
        $existingMeetings = Meeting::query()
            ->whereIn('coach_id', $coachIds)
            ->whereBetween('scheduled_at', [$dayStart, $dayEnd])
            ->get(['coach_id', 'scheduled_at']);

        // 予約済スロットを (coach_id => Set<H:i>) で索引化
        $bookedByCoach = $existingMeetings
            ->groupBy('coach_id')
            ->map(fn ($rows) => $rows->map(fn (Meeting $m) => $m->scheduled_at->format('H:i'))->all());

        /** @var array<string, int> $slotCounts スロット開始時刻(H:i) → available coach 数 */
        $slotCounts = [];
        $now = now();

        foreach ($availabilities as $availability) {
            $slot = Carbon::parse($date->format('Y-m-d').' '.$availability->start_time);
            $end = Carbon::parse($date->format('Y-m-d').' '.$availability->end_time);

            while ($slot->copy()->addHour() <= $end) {
                $slotKey = $slot->format('H:i');
                $coachId = $availability->coach_id;
                $booked = $bookedByCoach[$coachId] ?? [];

                $googleBusy = $busyByCoach[$coachId] ?? [];

                // 予約時の入力チェック(after:now)と同じく、ちょうど今始まる枠も選べない
                if ($slot->greaterThan($now)
                    && ! in_array($slotKey, $booked, true)
                    && ! self::overlapsBusy($googleBusy, $slot, $slot->copy()->addHour())) {
                    $slotCounts[$slotKey] = ($slotCounts[$slotKey] ?? 0) + 1;
                }

                $slot->addHour();
            }
        }

        ksort($slotCounts);

        return collect($slotCounts)->map(function (int $count, string $time) use ($date) {
            $start = Carbon::parse($date->format('Y-m-d').' '.$time);

            return [
                'slot_start' => $start,
                'slot_end' => $start->copy()->addHour(),
                'available_coach_count' => $count,
            ];
        })->values();
    }

    /**
     * 指定 scheduled_at が certification 担当コーチ集合の有効枠内かを検証する。
     * 枠外なら MeetingOutOfAvailabilityException を throw する。
     *
     * @param array<string, list<array{start: Carbon, end: Carbon}>>|null $busyByCoach slotsForCertification() と同じ
     *
     * @throws MeetingOutOfAvailabilityException
     */
    public function validateSlot(Certification $certification, Carbon $scheduledAt, ?array $busyByCoach = null): void
    {
        $slots = $this->slotsForCertification($certification, $scheduledAt->copy()->startOfDay(), $busyByCoach);

        $matched = $slots->contains(
            fn (array $slot) => $slot['slot_start']->equalTo($scheduledAt) && $slot['available_coach_count'] > 0,
        );

        if (! $matched) {
            throw new MeetingOutOfAvailabilityException;
        }
    }

    /**
     * 担当コーチのうち連携済みのコーチについて、指定日 1 日分の Google の埋まりを取得する。
     * 予約処理が DB トランザクションに入る前に呼び、結果を validateSlot() などへ渡す。
     *
     * @return array<string, list<array{start: Carbon, end: Carbon}>> coach_id → Google の埋まり
     */
    public function busyRangesForCertification(Certification $certification, Carbon $date): array
    {
        return $this->googleCalendar->busyRangesByCoach(
            $certification->coaches()->get(),
            $date->copy()->startOfDay(),
            $date->copy()->endOfDay(),
        );
    }

    /**
     * [$start, $end) が埋まりの時間帯と 1 分でも重なるか(境界が接しているだけなら重ならない)。
     *
     * @param list<array{start: Carbon, end: Carbon}> $busyRanges
     */
    public static function overlapsBusy(array $busyRanges, Carbon $start, Carbon $end): bool
    {
        foreach ($busyRanges as $range) {
            if ($range['start']->lessThan($end) && $range['end']->greaterThan($start)) {
                return true;
            }
        }

        return false;
    }
}
