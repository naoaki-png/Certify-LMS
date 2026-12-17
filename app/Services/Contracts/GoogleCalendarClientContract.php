<?php

declare(strict_types=1);

namespace App\Services\Contracts;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleCalendarReauthorizationRequiredException;
use App\Models\GoogleCredential;
use App\Services\GoogleCalendar\GoogleCalendarEvent;
use App\Services\GoogleCalendar\GoogleToken;
use Carbon\Carbon;

/**
 * Google カレンダーとの通信の契約。対象はコーチのプライマリカレンダーだけ。
 *
 * 本物(GoogleCalendarClient)と Fake(FakeGoogleCalendarClient)を GoogleCalendarServiceProvider が切り替える。
 * 失敗の扱い(画面や予約を止めない・再連携を促す)は呼び出し側の GoogleCalendarService が決める。
 * アクセストークンの更新は実装側が行い、更新後のトークンは $credential に保存する。
 */
interface GoogleCalendarClientContract
{
    /** 同意画面の URL(オフラインアクセス・毎回同意・state 付き)。 */
    public function authorizationUrl(string $state): string;

    /**
     * 認可コードをトークンに交換し、プライマリカレンダーの ID も取得する。
     *
     * @throws GoogleCalendarException
     */
    public function exchangeCode(string $code): GoogleToken;

    /**
     * 期間内で「埋まり」とみなす予定の時間帯。終日の予定を含み、「予定なし」の予定は除く。
     *
     * @return list<array{start: Carbon, end: Carbon}>
     *
     * @throws GoogleCalendarReauthorizationRequiredException トークンの更新に失敗した
     * @throws GoogleCalendarException 上記以外の通信の失敗
     */
    public function busyRanges(GoogleCredential $credential, Carbon $from, Carbon $to): array;

    /**
     * 予定を登録し、予定の ID を返す。
     *
     * @throws GoogleCalendarReauthorizationRequiredException
     * @throws GoogleCalendarException
     */
    public function createEvent(GoogleCredential $credential, GoogleCalendarEvent $event): string;

    /**
     * 予定を削除する。Google 側に予定が無ければ(すでに削除済みでも)成功として扱う。
     *
     * @throws GoogleCalendarReauthorizationRequiredException
     * @throws GoogleCalendarException
     */
    public function deleteEvent(GoogleCredential $credential, string $eventId): void;
}
