<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Exceptions\GoogleCalendar\GoogleCalendarException;
use App\Models\GoogleCredential;
use App\Models\Payment;
use App\Providers\GoogleCalendarServiceProvider;
use App\Services\Contracts\GeminiClientContract;
use App\Services\Contracts\GoogleCalendarClientContract;
use App\Services\Contracts\StripeCheckoutClientContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * モックし忘れた外部通信が、3 連携とも止まってテストの失敗になること。
 */
#[Group('external')]
class ExternalRequestBlockTest extends TestCase
{
    use RefreshDatabase;

    public function test_gemini_request_is_blocked(): void
    {
        config(['ai-chat.gemini.api_key' => 'dummy']);

        $this->assertBlocked('generativelanguage.googleapis.com', fn () => app(GeminiClientContract::class)
            ->generate('指示', [['role' => 'user', 'text' => '質問']]));
    }

    public function test_google_calendar_request_is_blocked_even_if_app_swallows_the_exception(): void
    {
        config(['services.google_calendar.fake' => false]);
        (new GoogleCalendarServiceProvider($this->app))->register();
        $this->blockExternalRequests();

        $this->assertBlocked('www.googleapis.com', function () {
            try {
                app(GoogleCalendarClientContract::class)->deleteEvent(GoogleCredential::factory()->create(), 'evt-1');
            } catch (GoogleCalendarException) {
                // 予約やキャンセルの処理は、Google の失敗をこのように受け流す
            }
        });
    }

    public function test_stripe_request_is_blocked(): void
    {
        config(['services.stripe.secret' => 'sk_test_dummy']);

        $this->assertBlocked('api.stripe.com', fn () => app(StripeCheckoutClientContract::class)
            ->createSession(Payment::factory()->create(), 'http://localhost/ok', 'http://localhost/ng'));
    }

    public function test_faked_request_is_not_reported(): void
    {
        Http::fake(['example.com/*' => Http::response('ok')]);

        $this->assertSame('ok', Http::get('https://example.com/a')->body());
        $this->assertNoExternalRequests();
    }

    private function assertBlocked(string $host, callable $request): void
    {
        try {
            $request();
        } catch (RuntimeException) {
            // 通信しようとした時点で例外になる
        }

        try {
            $this->assertNoExternalRequests();
        } catch (AssertionFailedError) {
            $blocked = $this->pullBlockedRequests();
            $this->assertCount(1, $blocked);
            $this->assertStringContainsString($host, $blocked[0]);

            return;
        }

        $this->fail('外部通信が検知されませんでした: '.$host);
    }
}
