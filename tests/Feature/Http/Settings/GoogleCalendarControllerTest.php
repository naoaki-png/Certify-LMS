<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Settings;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Models\GoogleCredential;
use App\Models\User;
use App\Services\Contracts\GoogleCalendarClientContract;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * コーチの Google カレンダー連携・解除の画面フロー(S-A-01)。Google には Fake を使う。
 */
#[Group('external')]
class GoogleCalendarControllerTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION_KEY = 'google_calendar_oauth';

    private User $coach;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coach = User::factory()->coach()->inProgress()->create();
    }

    public function test_redirect_stores_state_and_sends_coach_to_consent_screen(): void
    {
        $response = $this->actingAs($this->coach)
            ->get(route('settings.google-calendar.redirect', ['redirect_path' => '/settings/availability']));

        $oauth = session(self::SESSION_KEY);
        $this->assertSame('/settings/availability', $oauth['redirect_path']);
        $this->assertSame(40, strlen($oauth['state']));
        $response->assertRedirect(route('settings.google-calendar.callback', ['code' => 'fake-code', 'state' => $oauth['state']]));
    }

    /**
     * @dataProvider unsafeRedirectPaths
     */
    public function test_redirect_ignores_redirect_path_outside_this_site(string $path): void
    {
        $this->actingAs($this->coach)
            ->get(route('settings.google-calendar.redirect', ['redirect_path' => $path]));

        $this->assertSame('/settings/availability', session(self::SESSION_KEY)['redirect_path']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeRedirectPaths(): array
    {
        return [
            '別ホストの URL' => ['https://evil.example.com/'],
            'スキーム省略の URL' => ['//evil.example.com/'],
            'バックスラッシュ' => ['/\\evil.example.com/'],
            '相対パス' => ['settings/availability'],
        ];
    }

    public function test_callback_with_valid_state_connects_and_returns_to_redirect_path(): void
    {
        $response = $this->actingAs($this->coach)
            ->withSession([self::SESSION_KEY => ['state' => 'valid-state', 'redirect_path' => '/settings/availability']])
            ->get(route('settings.google-calendar.callback', ['code' => 'fake-code', 'state' => 'valid-state']));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('success', 'Google カレンダーと連携しました。');
        $this->assertDatabaseHas('google_credentials', [
            'user_id' => $this->coach->id,
            'access_token' => 'fake-access-token',
            'refresh_token' => 'fake-refresh-token',
            'calendar_id' => FakeGoogleCalendarClient::CALENDAR_ID,
        ]);
        $this->assertNull(session(self::SESSION_KEY), 'state は 1 回で捨てる');
    }

    public function test_reconnect_overwrites_existing_credential(): void
    {
        GoogleCredential::factory()->forCoach($this->coach)->create(['access_token' => 'old', 'calendar_id' => 'old@example.com']);

        $this->actingAs($this->coach)
            ->withSession([self::SESSION_KEY => ['state' => 'valid-state', 'redirect_path' => '/settings/availability']])
            ->get(route('settings.google-calendar.callback', ['code' => 'fake-code', 'state' => 'valid-state']));

        $this->assertSame(1, GoogleCredential::query()->where('user_id', $this->coach->id)->count());
        $this->assertDatabaseHas('google_credentials', [
            'user_id' => $this->coach->id,
            'access_token' => 'fake-access-token',
            'calendar_id' => FakeGoogleCalendarClient::CALENDAR_ID,
        ]);
    }

    public function test_callback_with_wrong_state_is_rejected(): void
    {
        $response = $this->actingAs($this->coach)
            ->withSession([self::SESSION_KEY => ['state' => 'valid-state', 'redirect_path' => '/settings/availability']])
            ->get(route('settings.google-calendar.callback', ['code' => 'fake-code', 'state' => 'forged-state']));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('google_credentials', 0);
    }

    public function test_callback_without_started_flow_is_rejected(): void
    {
        $response = $this->actingAs($this->coach)
            ->get(route('settings.google-calendar.callback', ['code' => 'fake-code', 'state' => 'any']));

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('google_credentials', 0);
    }

    public function test_callback_when_coach_denied_consent_returns_with_message(): void
    {
        $response = $this->actingAs($this->coach)
            ->withSession([self::SESSION_KEY => ['state' => 'valid-state', 'redirect_path' => '/settings/availability']])
            ->get(route('settings.google-calendar.callback', ['error' => 'access_denied', 'state' => 'valid-state']));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('info', 'Google カレンダーとの連携をキャンセルしました。');
        $this->assertDatabaseCount('google_credentials', 0);
    }

    public function test_callback_when_code_exchange_fails_returns_with_error(): void
    {
        $client = Mockery::mock(GoogleCalendarClientContract::class);
        $client->shouldReceive('exchangeCode')->andThrow(new GoogleCalendarException('invalid_grant'));
        $this->app->instance(GoogleCalendarClientContract::class, $client);

        $response = $this->actingAs($this->coach)
            ->withSession([self::SESSION_KEY => ['state' => 'valid-state', 'redirect_path' => '/settings/availability']])
            ->get(route('settings.google-calendar.callback', ['code' => 'bad', 'state' => 'valid-state']));

        $response->assertRedirect('/settings/availability');
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('google_credentials', 0);
    }

    public function test_destroy_disconnects(): void
    {
        $credential = GoogleCredential::factory()->forCoach($this->coach)->create();

        $response = $this->actingAs($this->coach)->delete(route('settings.google-calendar.destroy'));

        $response->assertRedirect(route('settings.availability.index'));
        $response->assertSessionHas('success', 'Google カレンダーとの連携を解除しました。');
        $this->assertModelMissing($credential);
    }

    public function test_destroy_affects_only_own_credential(): void
    {
        $other = GoogleCredential::factory()->create();

        $this->actingAs($this->coach)->delete(route('settings.google-calendar.destroy'));

        $this->assertModelExists($other);
    }

    public function test_settings_page_shows_connection_state(): void
    {
        $this->actingAs($this->coach)->get(route('settings.availability.index'))
            ->assertOk()
            ->assertSee('Googleカレンダーと連携する');

        GoogleCredential::factory()->forCoach($this->coach)->create(['calendar_id' => 'coach@example.com']);

        // 1 回目の表示で読み込んだ「未連携」を持ち越さないよう、ユーザーを読み直す
        $this->actingAs($this->coach->fresh())->get(route('settings.availability.index'))
            ->assertOk()
            ->assertSee('coach@example.com')
            ->assertDontSee('Googleカレンダーと連携する');
    }

    /**
     * @dataProvider nonCoachRoles
     */
    public function test_non_coach_cannot_use_google_calendar_routes(string $role): void
    {
        $user = User::factory()->{$role}()->create();

        $this->actingAs($user)->get(route('settings.google-calendar.redirect'))->assertForbidden();
        $this->actingAs($user)->get(route('settings.google-calendar.callback', ['code' => 'x', 'state' => 'x']))->assertForbidden();
        $this->actingAs($user)->delete(route('settings.google-calendar.destroy'))->assertForbidden();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonCoachRoles(): array
    {
        return [
            '受講生' => ['student'],
            '管理者' => ['admin'],
        ];
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('settings.google-calendar.redirect'))->assertRedirect(route('login'));
    }
}
