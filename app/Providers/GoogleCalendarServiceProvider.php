<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Contracts\GoogleCalendarClientContract;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
use GuzzleHttp\Client as HttpClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * Google カレンダー連携(S-A-01)の依存登録。
 *
 * GOOGLE_CALENDAR_FAKE=true(開発環境・テスト)なら Google に接続しない Fake を、
 * それ以外は本物のクライアントを GoogleCalendarClientContract に bind する。
 * Fake は 1 リクエストの中で同じインスタンスを使う(登録した予定をテストで確かめるため)。
 */
final class GoogleCalendarServiceProvider extends ServiceProvider
{
    /** google/apiclient に渡す HTTP クライアント。テストではここを差し替えて、実際の通信を止める */
    public const HTTP_CLIENT = 'google-calendar.http';

    public function register(): void
    {
        // http_errors=false: トークンの取得失敗を例外ではなく error 付きの応答として受け取る(google/apiclient の既定と同じ)
        $this->app->bind(self::HTTP_CLIENT, fn () => new HttpClient([
            'http_errors' => false,
            'timeout' => config('services.google_calendar.timeout'),
            'connect_timeout' => config('services.google_calendar.timeout'),
        ]));

        if (config('services.google_calendar.fake')) {
            $this->app->singleton(GoogleCalendarClientContract::class, fn () => new FakeGoogleCalendarClient);

            return;
        }

        $this->app->singleton(
            GoogleCalendarClientContract::class,
            fn (Application $app) => new GoogleCalendarClient(
                config('services.google_calendar'),
                $app->make(self::HTTP_CLIENT),
            ),
        );
    }
}
