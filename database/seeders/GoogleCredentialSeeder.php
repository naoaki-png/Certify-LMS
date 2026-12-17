<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\GoogleCredential;
use App\Models\User;
use App\Services\GoogleCalendar\FakeGoogleCalendarClient;
use Illuminate\Database\Seeder;

/**
 * Google カレンダー連携(S-A-01)の初期データ。
 *
 * - コーチ太郎(coach@certify-lms.test): 連携済み。GOOGLE_CALENDAR_FAKE=true なら毎日 19:00〜20:00 が
 *   Google の予定で埋まるので、平日 19:00〜21:00 の枠のうち 20:00 だけが予約画面に出る
 * - コーチ花子(coach2@certify-lms.test): 未連携(従来どおりの空き判定)
 *
 * トークンはダミー値。本物の Google に接続する設定(FAKE=false)では、通信に失敗して未連携と同じ動きになる。
 */
final class GoogleCredentialSeeder extends Seeder
{
    public function run(): void
    {
        $coach = User::query()->where('email', 'coach@certify-lms.test')->first();
        if ($coach === null) {
            return;
        }

        GoogleCredential::query()->updateOrCreate(
            ['user_id' => $coach->id],
            [
                'access_token' => 'seed-dummy-access-token',
                'refresh_token' => 'seed-dummy-refresh-token',
                'expires_at' => now()->addYear(),
                'calendar_id' => FakeGoogleCalendarClient::CALENDAR_ID,
                'connected_at' => now(),
            ],
        );
    }
}
