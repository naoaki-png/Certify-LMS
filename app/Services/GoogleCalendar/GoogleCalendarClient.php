<?php

declare(strict_types=1);

namespace App\Services\GoogleCalendar;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleCalendarReauthorizationRequiredException;
use App\Models\GoogleCredential;
use App\Services\Contracts\GoogleCalendarClientContract;
use Carbon\Carbon;
use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Exception as GoogleServiceException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\ClientInterface;
use Throwable;

/**
 * Google Calendar API(google/apiclient)を使う本物の実装。
 *
 * - スコープは calendar.events だけ(予定の一覧・登録・削除)。空き判定は events.list で行う
 *   (freebusy は「予定なし」の終日予定などを区別できないうえ、別のスコープが要るため使わない)
 * - アクセストークンが切れていれば、通信の前に更新する。API が 401 を返したときも 1 回だけ更新して再試行する
 * - それ以外の失敗は再試行しない(Q21)。タイムアウトは config('services.google_calendar.timeout') 秒
 */
final class GoogleCalendarClient implements GoogleCalendarClientContract
{
    private const CALENDAR = 'primary';

    private readonly ClientInterface $http;

    /**
     * @param array{client_id: ?string, client_secret: ?string, redirect: ?string, timeout: int|float} $config
     */
    public function __construct(
        private readonly array $config,
        ?ClientInterface $http = null,
    ) {
        // http_errors=false: トークンの取得失敗を例外ではなく error 付きの応答として受け取る(google/apiclient の既定と同じ)
        $this->http = $http ?? new HttpClient([
            'http_errors' => false,
            'timeout' => $config['timeout'],
            'connect_timeout' => $config['timeout'],
        ]);
    }

    public function authorizationUrl(string $state): string
    {
        $client = $this->newClient();
        $client->setState($state);

        return $client->createAuthUrl();
    }

    public function exchangeCode(string $code): GoogleToken
    {
        $client = $this->newClient();

        try {
            $token = $client->fetchAccessTokenWithAuthCode($code);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('認可コードの交換に失敗しました。', 0, $e);
        }

        if (isset($token['error']) || empty($token['access_token']) || empty($token['refresh_token'])) {
            throw new GoogleCalendarException('認可コードの交換に失敗しました: '.($token['error'] ?? 'トークンがありません'));
        }

        try {
            // プライマリカレンダーの名前(既定は Google アカウントのメールアドレス)を ID として表示に使う
            $summary = (new Calendar($client))->events->listEvents(self::CALENDAR, ['maxResults' => 1])->getSummary();
        } catch (Throwable $e) {
            throw new GoogleCalendarException('カレンダー情報の取得に失敗しました。', 0, $e);
        }

        return new GoogleToken(
            accessToken: $token['access_token'],
            refreshToken: $token['refresh_token'],
            expiresAt: now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
            calendarId: $summary !== null && $summary !== '' ? $summary : self::CALENDAR,
        );
    }

    public function busyRanges(GoogleCredential $credential, Carbon $from, Carbon $to): array
    {
        return $this->call($credential, function (Calendar $calendar) use ($from, $to) {
            $ranges = [];
            $pageToken = null;

            do {
                $events = $calendar->events->listEvents(self::CALENDAR, array_filter([
                    'timeMin' => $from->toRfc3339String(),
                    'timeMax' => $to->toRfc3339String(),
                    'singleEvents' => true,
                    'maxResults' => 250,
                    'pageToken' => $pageToken,
                ]));

                foreach ($events->getItems() as $event) {
                    $range = $this->busyRangeOf($event);
                    if ($range !== null) {
                        $ranges[] = $range;
                    }
                }

                $pageToken = $events->getNextPageToken();
            } while ($pageToken !== null);

            return $ranges;
        });
    }

    public function createEvent(GoogleCredential $credential, GoogleCalendarEvent $event): string
    {
        return $this->call($credential, function (Calendar $calendar) use ($event) {
            $timezone = config('app.timezone');

            $created = $calendar->events->insert(self::CALENDAR, new Event(array_filter([
                'summary' => $event->summary,
                'description' => $event->description,
                'location' => $event->location,
                'start' => ['dateTime' => $event->start->toRfc3339String(), 'timeZone' => $timezone],
                'end' => ['dateTime' => $event->end->toRfc3339String(), 'timeZone' => $timezone],
            ], fn ($value) => $value !== null)));

            return (string) $created->getId();
        });
    }

    public function deleteEvent(GoogleCredential $credential, string $eventId): void
    {
        $this->call($credential, function (Calendar $calendar) use ($eventId) {
            try {
                $calendar->events->delete(self::CALENDAR, $eventId);
            } catch (GoogleServiceException $e) {
                // Google 側ですでに削除されている(404 / 410)なら成功として扱う(Q17)
                if (! in_array($e->getCode(), [404, 410], true)) {
                    throw $e;
                }
            }
        });
    }

    /**
     * 「予定なし」(transparent)の予定とキャンセル済みの予定は除く。終日の予定は日付の範囲を埋まりにする。
     *
     * @return array{start: Carbon, end: Carbon}|null
     */
    private function busyRangeOf(Event $event): ?array
    {
        if ($event->getStatus() === 'cancelled' || $event->getTransparency() === 'transparent') {
            return null;
        }

        $timezone = config('app.timezone');
        $start = $event->getStart();
        $end = $event->getEnd();
        if ($start === null || $end === null) {
            return null;
        }

        if ($start->getDateTime() !== null) {
            return [
                'start' => Carbon::parse($start->getDateTime())->setTimezone($timezone),
                'end' => Carbon::parse($end->getDateTime())->setTimezone($timezone),
            ];
        }

        // 終日の予定: end.date は翌日(その日を含まない)
        return [
            'start' => Carbon::parse($start->getDate(), $timezone)->startOfDay(),
            'end' => Carbon::parse($end->getDate(), $timezone)->startOfDay(),
        ];
    }

    /**
     * トークンを用意して API を呼ぶ。401 なら 1 回だけトークンを更新して再試行する。
     *
     * @template T
     *
     * @param callable(Calendar): T $request
     *
     * @return T
     */
    private function call(GoogleCredential $credential, callable $request): mixed
    {
        if ($credential->accessTokenExpired()) {
            $this->refresh($credential);
        }

        try {
            return $request($this->calendarFor($credential));
        } catch (GoogleServiceException $e) {
            if ($e->getCode() !== 401) {
                throw new GoogleCalendarException('Google カレンダーの API がエラーを返しました。', 0, $e);
            }
        } catch (Throwable $e) {
            throw new GoogleCalendarException('Google カレンダーとの通信に失敗しました。', 0, $e);
        }

        $this->refresh($credential);

        try {
            return $request($this->calendarFor($credential));
        } catch (Throwable $e) {
            throw new GoogleCalendarException('トークン更新後の再試行に失敗しました。', 0, $e);
        }
    }

    /**
     * @throws GoogleCalendarReauthorizationRequiredException Google がトークンの更新を拒否した
     * @throws GoogleCalendarException 通信そのものの失敗
     */
    private function refresh(GoogleCredential $credential): void
    {
        try {
            $token = $this->newClient()->fetchAccessTokenWithRefreshToken($credential->refresh_token);
        } catch (Throwable $e) {
            throw new GoogleCalendarException('アクセストークンの更新で通信に失敗しました。', 0, $e);
        }

        // invalid_grant = 連携の取り消し・リフレッシュトークンの失効。コーチの再連携でしか直らない
        if (($token['error'] ?? null) === 'invalid_grant') {
            throw new GoogleCalendarReauthorizationRequiredException('アクセストークンの更新を Google が拒否しました: invalid_grant');
        }

        // それ以外(クライアント設定の誤り・Google 側の障害など)はコーチの操作では直らないので、連携は残す
        if (isset($token['error']) || empty($token['access_token'])) {
            throw new GoogleCalendarException('アクセストークンの更新に失敗しました: '.($token['error'] ?? 'トークンがありません'));
        }

        $credential->update(array_filter([
            'access_token' => $token['access_token'],
            // Google はリフレッシュトークンを返さないことがある(そのときは今のものを使い続ける)
            'refresh_token' => $token['refresh_token'] ?? null,
            'expires_at' => now()->addSeconds((int) ($token['expires_in'] ?? 3600)),
        ]));
    }

    private function calendarFor(GoogleCredential $credential): Calendar
    {
        $client = $this->newClient();
        // refresh_token を渡さない: 更新はこのクラスが自分で行う(ライブラリの自動更新と二重にしない)
        $client->setAccessToken([
            'access_token' => $credential->access_token,
            'expires_in' => max(0, now()->diffInSeconds($credential->expires_at, false)),
            'created' => now()->getTimestamp(),
        ]);

        return new Calendar($client);
    }

    private function newClient(): Client
    {
        $client = new Client;
        $client->setClientId((string) $this->config['client_id']);
        $client->setClientSecret((string) $this->config['client_secret']);
        $client->setRedirectUri((string) $this->config['redirect']);
        $client->setScopes([Calendar::CALENDAR_EVENTS]);
        // リフレッシュトークンを受け取るため、オフラインアクセス + 毎回同意画面を出す
        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setHttpClient($this->http);

        return $client;
    }
}
