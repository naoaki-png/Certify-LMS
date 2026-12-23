<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Exceptions\AiChat\DailyMessageLimitExceededException;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\RateLimiter;

/**
 * AI 相談の 1 日の送信回数を数える。日本時間 0 時で区切る。
 *
 * メッセージの件数で数えると、会話を削除したときに回数が戻ってしまうため、別に数える。
 */
final class DailyMessageLimiter
{
    private const TIMEZONE = 'Asia/Tokyo';

    /**
     * 回数は増やさずに、まだ送れるかだけを確かめる。
     *
     * @throws DailyMessageLimitExceededException
     */
    public function ensureAvailable(User $student): void
    {
        if (RateLimiter::attempts($this->key($student)) >= $this->limit()) {
            throw new DailyMessageLimitExceededException;
        }
    }

    /**
     * 1 回分を数える。
     *
     * @throws DailyMessageLimitExceededException
     */
    public function consume(User $student): void
    {
        $this->ensureAvailable($student);

        // 同時に送られても超えないよう、足したあとの回数でも確かめる
        if (RateLimiter::hit($this->key($student), $this->secondsUntilMidnight()) > $this->limit()) {
            throw new DailyMessageLimitExceededException;
        }
    }

    private function key(User $student): string
    {
        return 'ai-chat-messages:'.$student->id.':'.$this->now()->toDateString();
    }

    private function secondsUntilMidnight(): int
    {
        return max(1, (int) $this->now()->diffInSeconds($this->now()->addDay()->startOfDay()));
    }

    private function now(): CarbonInterface
    {
        return now(self::TIMEZONE)->toImmutable();
    }

    private function limit(): int
    {
        return (int) config('ai-chat.daily_message_limit');
    }
}
