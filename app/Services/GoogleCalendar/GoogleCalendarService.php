<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarReauthorizationRequiredException;
use App\Models\GoogleCredential;
use App\Models\Meeting;
use App\Models\User;
use App\Services\Contracts\GoogleCalendarClientContract;
use App\Services\Notification\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 面談機能から Google カレンダーを使うときの窓口。通信の失敗で面談機能を止めないことを受け持つ。
 *
 * - 未連携のコーチには何もしない(空き判定は従来どおり、予定の登録・削除もしない)
 * - 通信に失敗したら、ログに残して未連携と同じ動きにする(例外を外へ出さない)
 * - トークンの更新に失敗したら、連携情報を削除して(画面は「未連携」になる)、コーチに再連携を促す通知を送る(Q18)
 * - DB トランザクションの外から呼ぶ(Google の応答待ちで行ロックを持ち続けないため)
 */
final class GoogleCalendarService
{
    public function __construct(
        private readonly GoogleCalendarClientContract $client,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * 連携済みコーチごとの「埋まり」の時間帯。未連携のコーチと、通信に失敗したコーチはキーを持たない。
     *
     * @param Collection<int, User> $coaches
     *
     * @return array<string, list<array{start: Carbon, end: Carbon}>> coach_id → 埋まりの時間帯
     */
    public function busyRangesByCoach(Collection $coaches, Carbon $from, Carbon $to): array
    {
        if ($coaches->isEmpty()) {
            return [];
        }

        $credentials = GoogleCredential::query()
            ->whereIn('user_id', $coaches->pluck('id')->all())
            ->get();

        $busy = [];
        foreach ($credentials as $credential) {
            try {
                $busy[$credential->user_id] = $this->client->busyRanges($credential, $from, $to);
            } catch (Throwable $e) {
                $this->handleFailure($credential, $e, 'busy_ranges');
            }
        }

        return $busy;
    }

    /**
     * 面談の予定をコーチのカレンダーへ登録し、予定の ID を面談に保存する。予約の確定後に呼ぶ(Q16)。
     */
    public function registerMeeting(Meeting $meeting): void
    {
        $credential = GoogleCredential::query()->where('user_id', $meeting->coach_id)->first();
        if ($credential === null) {
            return;
        }

        try {
            $eventId = $this->client->createEvent($credential, $this->eventFor($meeting));
            $meeting->forceFill(['google_event_id' => $eventId])->save();
        } catch (Throwable $e) {
            $this->handleFailure($credential, $e, 'create_event', $meeting);
        }
    }

    /**
     * 面談の予定をコーチのカレンダーから削除する。キャンセルの確定後に呼ぶ。
     * 予定を登録していない面談や、連携を解除したコーチの面談には何もしない。
     */
    public function removeMeeting(Meeting $meeting): void
    {
        if ($meeting->google_event_id === null) {
            return;
        }

        $credential = GoogleCredential::query()->where('user_id', $meeting->coach_id)->first();
        if ($credential === null) {
            return;
        }

        try {
            $this->client->deleteEvent($credential, $meeting->google_event_id);
        } catch (Throwable $e) {
            $this->handleFailure($credential, $e, 'delete_event', $meeting);
        }
    }

    /** 件名は受講生名と資格名、説明は話題と面談 URL、場所は面談 URL(Q15)。 */
    private function eventFor(Meeting $meeting): GoogleCalendarEvent
    {
        $meeting->loadMissing(['student', 'enrollment.certification']);

        $url = $meeting->meeting_url_snapshot;
        $description = implode("\n", [
            '話題: '.($meeting->topic !== null && $meeting->topic !== '' ? $meeting->topic : '(未入力)'),
            '面談 URL: '.($url ?? '(未設定)'),
        ]);

        return new GoogleCalendarEvent(
            summary: sprintf('面談: %s(%s)', $meeting->student->name, $meeting->enrollment->certification->name),
            description: $description,
            location: $url,
            start: $meeting->scheduled_at->copy(),
            end: $meeting->scheduled_at->copy()->addHour(),
        );
    }

    private function handleFailure(GoogleCredential $credential, Throwable $e, string $operation, ?Meeting $meeting = null): void
    {
        $context = [
            'operation' => $operation,
            'coach_id' => $credential->user_id,
            'meeting_id' => $meeting?->id,
            'error' => $e->getMessage(),
        ];

        if (! $e instanceof GoogleCalendarReauthorizationRequiredException) {
            Log::warning('Google カレンダーとの通信に失敗しました。', $context);

            return;
        }

        Log::warning('Google カレンダーのトークン更新に失敗したため、連携を解除しました。', $context);

        $coach = $credential->user;
        $credential->delete();

        if ($coach !== null) {
            $this->notifications->googleCalendarReconnectRequired($coach);
        }
    }
}
