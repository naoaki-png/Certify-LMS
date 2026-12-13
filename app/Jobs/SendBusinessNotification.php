<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\User;
use App\Notifications\BusinessNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 業務通知 1 件(宛先 1 人分)を、アプリ内通知 → メールの順に送るジョブ。
 *
 * - 宛先 1 人につき 1 ジョブ。送信順は保証しない
 * - トランザクションの確定後にキューへ積む(ロールバックされた操作の通知は送らない)
 * - channel ごとに結果をログへ残す(`notification.sent` / `notification.failed`)
 * - 失敗したら、待ち時間を段階的に延ばして再試行する(BACKOFF)。上限を超えたら失敗ジョブとして記録する
 * - 再試行では、作成済みのアプリ内通知は作り直さず、残りのメールだけを送る
 * - アプリ内通知を作れなかったときは、メールも送らない(アプリ内通知を「送信済み」の記録として使うため)
 */
final class SendBusinessNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** 再試行までの待ち時間(秒)。1 回目の失敗後 10 秒、2 回目の後 60 秒、3 回目の後 300 秒。 */
    public const BACKOFF = [10, 60, 300];

    /** 最初の 1 回を含めた実行回数の上限(最初の 1 回 + 再試行 3 回)。 */
    public int $tries = 4;

    public function __construct(
        public readonly BusinessNotification $notification,
        public readonly User $recipient,
    ) {
        $this->afterCommit();
    }

    public function handle(): void
    {
        $stored = DatabaseNotification::query()->whereKey($this->notification->id)->exists();

        if (! $stored) {
            // キューで待っている間に、同じ内容が別のジョブで届いていれば送らない(面談リマインダーの二重配信防止)。
            if ($this->notification->alreadyDelivered($this->recipient)) {
                return;
            }

            if (! $this->sendOn('database')) {
                return;
            }
        }

        $this->sendOn('mail');
    }

    private function sendOn(string $channel): bool
    {
        $context = [
            'channel' => $channel,
            'notification_type' => $this->notification->notificationType(),
            'notification_id' => $this->notification->id,
            'recipient_id' => $this->recipient->id,
            'attempt' => $this->attempts(),
        ];

        try {
            $this->recipient->notifyNow($this->notification, [$channel]);
            Log::info('notification.sent', $context);

            return true;
        } catch (Throwable $e) {
            Log::error('notification.failed', $context + ['error' => $e->getMessage()]);
            $this->retryOrFail($e);

            return false;
        }
    }

    /**
     * 上限に達していなければ待ってから再試行し、達していれば失敗ジョブとして記録する。
     * 例外を外に投げないのは、同期実行(sync)のときに呼び出し元の業務処理まで失敗させないため。
     */
    private function retryOrFail(Throwable $e): void
    {
        $attempt = $this->attempts();

        if ($attempt < $this->tries) {
            $this->release(self::BACKOFF[$attempt - 1] ?? self::BACKOFF[array_key_last(self::BACKOFF)]);

            return;
        }

        $this->fail($e);
    }
}
