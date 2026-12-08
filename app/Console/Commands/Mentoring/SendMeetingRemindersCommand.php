<?php

declare(strict_types=1);

namespace App\Console\Commands\Mentoring;

use App\Enums\MeetingReminderWindow;
use App\Enums\MeetingStatus;
use App\Models\Meeting;
use App\Services\Notification\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * 予約済みの面談の当事者へ、リマインダー(アプリ内 + メール)を送る Schedule Command。
 *
 * 再実行されても、送信済みの宛先には送らない(NotificationService が通知データで判定する)。
 * 手動実行と定期実行が重なった場合に備え、面談 × タイミングごとにロックを取ってから判定・送信する。
 */
class SendMeetingRemindersCommand extends Command
{
    private const CHUNK_SIZE = 100;

    private const LOCK_SECONDS = 60;

    protected $signature = 'notifications:send-meeting-reminders {--window= : eve(前日) または one_hour_before(1 時間前)}';

    protected $description = '予約済みの面談のリマインダー(前日 / 1 時間前)を送る';

    public function handle(NotificationService $notifications): int
    {
        $window = MeetingReminderWindow::tryFrom((string) $this->option('window'));

        if ($window === null) {
            $this->error('--window には eve か one_hour_before を指定してください。');

            return self::INVALID;
        }

        $count = 0;

        Meeting::query()
            ->where('status', MeetingStatus::Reserved->value)
            ->whereBetween('scheduled_at', $window->range(now()))
            ->with(['student', 'coach', 'enrollment' => fn ($query) => $query->withTrashed()->with('certification')])
            ->chunkById(self::CHUNK_SIZE, function ($meetings) use ($notifications, $window, &$count): void {
                foreach ($meetings as $meeting) {
                    Cache::lock("meeting-reminder:{$window->value}:{$meeting->id}", self::LOCK_SECONDS)
                        ->get(function () use ($notifications, $meeting, $window, &$count): void {
                            $count += $notifications->meetingReminder($meeting, $window);
                        });
                }
            });

        $this->info("面談リマインダーを {$count} 件送りました。");

        return self::SUCCESS;
    }
}
