<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Models\GoogleCredential;
use App\Services\Contracts\GoogleCalendarClientContract;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Str;
use Throwable;

/**
 * Google に接続しない Fake。開発環境(GOOGLE_CALENDAR_FAKE=true)とテストで使う。
 *
 * - 同意画面へは行かず、そのまま callback へ戻る(認可コード fake-code)
 * - 連携済みコーチは毎日 $dailyBusy の時間帯が「埋まり」になる(既定は 19:00〜20:00)
 * - 登録・削除した予定は $createdEvents / $deletedEventIds に記録する(テストで確かめる用)
 * - $failWith に例外を入れると、次の呼び出しから busyRanges / createEvent / deleteEvent がそれを投げる
 */
final class FakeGoogleCalendarClient implements GoogleCalendarClientContract
{
    public const CALENDAR_ID = 'fake-coach@example.com';

    /** @var array<string, GoogleCalendarEvent> 予定 ID → 登録した中身 */
    public array $createdEvents = [];

    /** @var list<string> */
    public array $deletedEventIds = [];

    public ?Throwable $failWith = null;

    /**
     * @param list<array{0: string, 1: string}> $dailyBusy 毎日埋まりにする時間帯(H:i の組)
     */
    public function __construct(
        public array $dailyBusy = [['19:00', '20:00']],
    ) {}

    public function authorizationUrl(string $state): string
    {
        return route('settings.google-calendar.callback', ['code' => 'fake-code', 'state' => $state]);
    }

    public function exchangeCode(string $code): GoogleToken
    {
        return new GoogleToken(
            accessToken: 'fake-access-token',
            refreshToken: 'fake-refresh-token',
            expiresAt: now()->addHour(),
            calendarId: self::CALENDAR_ID,
        );
    }

    public function busyRanges(GoogleCredential $credential, Carbon $from, Carbon $to): array
    {
        $this->throwIfFailing();

        $ranges = [];
        foreach (CarbonPeriod::create($from->copy()->startOfDay(), '1 day', $to->copy()->startOfDay()) as $day) {
            foreach ($this->dailyBusy as [$start, $end]) {
                $ranges[] = [
                    'start' => Carbon::parse($day->format('Y-m-d').' '.$start),
                    'end' => Carbon::parse($day->format('Y-m-d').' '.$end),
                ];
            }
        }

        return $ranges;
    }

    public function createEvent(GoogleCredential $credential, GoogleCalendarEvent $event): string
    {
        $this->throwIfFailing();

        $id = 'fake-'.Str::lower((string) Str::ulid());
        $this->createdEvents[$id] = $event;

        return $id;
    }

    public function deleteEvent(GoogleCredential $credential, string $eventId): void
    {
        $this->throwIfFailing();

        $this->deletedEventIds[] = $eventId;
    }

    private function throwIfFailing(): void
    {
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
    }
}
