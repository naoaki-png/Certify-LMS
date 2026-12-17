<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Contracts\GoogleCalendarClientContract;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use App\Services\GoogleCalendar\GoogleCalendarClient;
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
    public function register(): void
    {
        if (config('services.google_calendar.fake')) {
            $this->app->singleton(GoogleCalendarClientContract::class, fn () => new FakeGoogleCalendarClient);

            return;
        }

        $this->app->singleton(
            GoogleCalendarClientContract::class,
            fn () => new GoogleCalendarClient(config('services.google_calendar')),
        );
    }
}
