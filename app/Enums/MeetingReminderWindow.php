<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonInterface;

/**
 * 面談リマインダーの配信タイミング。値はコマンドの `--window` と通知データの `reminder_window` に使う。
 */
enum MeetingReminderWindow: string
{
    case Eve = 'eve';
    case OneHourBefore = 'one_hour_before';

    /**
     * 対象になる面談の開始時刻の範囲(両端を含む)。
     *
     * - 前日: 実行日の翌日 0:00:00 〜 23:59:59
     * - 1 時間前: 実行時刻(秒は切り捨て)の 55 分後 〜 65 分後
     *
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    public function range(CarbonInterface $now): array
    {
        return match ($this) {
            self::Eve => [
                $now->copy()->addDay()->startOfDay(),
                $now->copy()->addDay()->endOfDay(),
            ],
            self::OneHourBefore => [
                $now->copy()->startOfMinute()->addMinutes(55),
                $now->copy()->startOfMinute()->addMinutes(65),
            ],
        };
    }
}
