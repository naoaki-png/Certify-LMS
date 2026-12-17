<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Exceptions\GoogleCalendar\GoogleCalendarReauthorizationRequiredException;
use App\Models\GoogleCredential;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarEvent;
use Carbon\Carbon;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/**
 * 本物の Google クライアント(S-A-01)。HTTP の応答を差し替えて、Google には接続しない。
 */
class GoogleCalendarClientTest extends TestCase
{
    use RefreshDatabase;

    private MockHandler $mock;

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    private GoogleCalendarClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock = new MockHandler;
        // 記録は送信の直前(認証ヘッダーが付いた後)で取る
        $stack = HandlerStack::create(Middleware::history($this->history)($this->mock));

        $this->client = new GoogleCalendarClient(
            ['client_id' => 'cid', 'client_secret' => 'secret', 'redirect' => 'http://localhost/settings/google-calendar/callback', 'timeout' => 5],
            new HttpClient(['handler' => $stack, 'http_errors' => false]),
        );
    }

    public function test_authorization_url_requests_offline_access_with_minimal_scope(): void
    {
        $url = $this->client->authorizationUrl('state-123');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('consent', $query['prompt']);
        $this->assertSame('state-123', $query['state']);
        $this->assertSame('https://www.googleapis.com/auth/calendar.events', $query['scope']);
        $this->assertSame('http://localhost/settings/google-calendar/callback', $query['redirect_uri']);
    }

    public function test_busy_ranges_include_all_day_events_and_exclude_free_and_cancelled_events(): void
    {
        $credential = GoogleCredential::factory()->create();
        $this->mock->append($this->jsonResponse(200, ['items' => [
            ['id' => 'a', 'status' => 'confirmed', 'start' => ['dateTime' => '2026-06-01T10:30:00+09:00'], 'end' => ['dateTime' => '2026-06-01T11:15:00+09:00']],
            ['id' => 'b', 'status' => 'confirmed', 'transparency' => 'transparent', 'start' => ['dateTime' => '2026-06-01T13:00:00+09:00'], 'end' => ['dateTime' => '2026-06-01T14:00:00+09:00']],
            ['id' => 'c', 'status' => 'confirmed', 'start' => ['date' => '2026-06-01'], 'end' => ['date' => '2026-06-02']],
            ['id' => 'd', 'status' => 'cancelled', 'start' => ['dateTime' => '2026-06-01T15:00:00+09:00'], 'end' => ['dateTime' => '2026-06-01T16:00:00+09:00']],
            ['id' => 'e', 'status' => 'confirmed', 'start' => ['dateTime' => '2026-06-01T08:00:00Z'], 'end' => ['dateTime' => '2026-06-01T09:00:00Z']],
        ]]));

        $ranges = $this->client->busyRanges($credential, Carbon::parse('2026-06-01 00:00'), Carbon::parse('2026-06-01 23:59:59'));

        $this->assertSame([
            ['2026-06-01 10:30', '2026-06-01 11:15'],
            ['2026-06-01 00:00', '2026-06-02 00:00'],
            ['2026-06-01 17:00', '2026-06-01 18:00'], // UTC の予定は東京時間に直す
        ], array_map(fn (array $r) => [$r['start']->format('Y-m-d H:i'), $r['end']->format('Y-m-d H:i')], $ranges));

        $query = $this->history[0]['request']->getUri()->getQuery();
        $this->assertStringContainsString('singleEvents=true', $query);
        $this->assertStringContainsString('timeMin=', $query);
        $this->assertSame('Bearer '.$credential->access_token, $this->history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_busy_ranges_follow_next_page(): void
    {
        $credential = GoogleCredential::factory()->create();
        $event = fn (string $h) => ['status' => 'confirmed', 'start' => ['dateTime' => "2026-06-01T{$h}:00:00+09:00"], 'end' => ['dateTime' => "2026-06-01T{$h}:30:00+09:00"]];
        $this->mock->append(
            $this->jsonResponse(200, ['items' => [$event('10')], 'nextPageToken' => 'p2']),
            $this->jsonResponse(200, ['items' => [$event('11')]]),
        );

        $ranges = $this->client->busyRanges($credential, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01 23:59'));

        $this->assertCount(2, $ranges);
        $this->assertStringContainsString('pageToken=p2', $this->history[1]['request']->getUri()->getQuery());
    }

    public function test_expired_access_token_is_refreshed_before_request(): void
    {
        $credential = GoogleCredential::factory()->expired()->create(['refresh_token' => 'refresh-1']);
        $this->mock->append(
            $this->jsonResponse(200, ['access_token' => 'new-access', 'expires_in' => 3599, 'token_type' => 'Bearer']),
            $this->jsonResponse(200, ['items' => []]),
        );

        $this->client->busyRanges($credential, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01 23:59'));

        $this->assertStringContainsString('oauth2.googleapis.com/token', (string) $this->history[0]['request']->getUri());
        $this->assertSame('Bearer new-access', $this->history[1]['request']->getHeaderLine('Authorization'));
        $credential->refresh();
        $this->assertSame('new-access', $credential->access_token);
        $this->assertSame('refresh-1', $credential->refresh_token, 'リフレッシュトークンが返らなければ今のものを使い続ける');
        $this->assertTrue($credential->expires_at->greaterThan(now()->addMinutes(50)));
    }

    public function test_unauthorized_response_refreshes_token_and_retries_once(): void
    {
        $credential = GoogleCredential::factory()->create();
        $this->mock->append(
            $this->jsonResponse(401, ['error' => ['code' => 401, 'message' => 'Invalid Credentials']]),
            $this->jsonResponse(200, ['access_token' => 'new-access', 'expires_in' => 3599]),
            $this->jsonResponse(200, ['items' => []]),
        );

        $ranges = $this->client->busyRanges($credential, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01 23:59'));

        $this->assertSame([], $ranges);
        $this->assertCount(3, $this->history);
        $this->assertSame('Bearer new-access', $this->history[2]['request']->getHeaderLine('Authorization'));
    }

    public function test_rejected_refresh_requires_reauthorization(): void
    {
        $credential = GoogleCredential::factory()->expired()->create();
        $this->mock->append($this->jsonResponse(400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']));

        $this->expectException(GoogleCalendarReauthorizationRequiredException::class);

        $this->client->busyRanges($credential, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01 23:59'));
    }

    public function test_refresh_failure_other_than_invalid_grant_keeps_connection(): void
    {
        $credential = GoogleCredential::factory()->expired()->create();
        $this->mock->append($this->jsonResponse(401, ['error' => 'invalid_client']));

        try {
            $this->client->busyRanges($credential, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01 23:59'));
            $this->fail('例外が投げられていない');
        } catch (GoogleCalendarException $e) {
            $this->assertNotInstanceOf(GoogleCalendarReauthorizationRequiredException::class, $e);
        }
    }

    public function test_server_error_is_not_retried(): void
    {
        $credential = GoogleCredential::factory()->create();
        $this->mock->append($this->jsonResponse(500, ['error' => ['code' => 500, 'message' => 'Backend Error']]));

        try {
            $this->client->busyRanges($credential, Carbon::parse('2026-06-01'), Carbon::parse('2026-06-01 23:59'));
            $this->fail('例外が投げられていない');
        } catch (GoogleCalendarException $e) {
            $this->assertNotInstanceOf(GoogleCalendarReauthorizationRequiredException::class, $e);
        }

        $this->assertCount(1, $this->history);
    }

    public function test_create_event_sends_meeting_details_and_returns_event_id(): void
    {
        $credential = GoogleCredential::factory()->create();
        $this->mock->append($this->jsonResponse(200, ['id' => 'evt-1']));

        $id = $this->client->createEvent($credential, new GoogleCalendarEvent(
            summary: '面談: 受講生(資格)',
            description: "話題: 相談\n面談 URL: https://meet.example.com/x",
            location: 'https://meet.example.com/x',
            start: Carbon::parse('2026-06-01 10:00'),
            end: Carbon::parse('2026-06-01 11:00'),
        ));

        $this->assertSame('evt-1', $id);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('面談: 受講生(資格)', $body['summary']);
        $this->assertSame('https://meet.example.com/x', $body['location']);
        $this->assertSame('2026-06-01T10:00:00+09:00', $body['start']['dateTime']);
        $this->assertSame('Asia/Tokyo', $body['end']['timeZone']);
    }

    /**
     * @dataProvider goneStatuses
     */
    public function test_delete_event_treats_missing_event_as_success(int $status): void
    {
        $credential = GoogleCredential::factory()->create();
        $this->mock->append($this->jsonResponse($status, ['error' => ['code' => $status, 'message' => 'Not Found']]));

        $this->client->deleteEvent($credential, 'evt-1');

        $this->assertSame('DELETE', $this->history[0]['request']->getMethod());
        $this->assertStringEndsWith('/calendars/primary/events/evt-1', $this->history[0]['request']->getUri()->getPath());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function goneStatuses(): array
    {
        return ['404' => [404], '410' => [410]];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonResponse(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
