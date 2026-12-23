<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use RuntimeException;
use Throwable;

/**
 * Gemini から回答を得られなかった(通信の失敗・タイムアウト・Gemini 側のエラー・空の回答など)。
 */
class GeminiException extends RuntimeException
{
    /**
     * @param int|null $upstreamStatus Gemini が返した HTTP ステータス。応答が届かなかったときは null
     */
    public function __construct(string $message, public readonly ?int $upstreamStatus = null, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * 受講生に見せる文言。
     */
    public function userMessage(): string
    {
        return match (true) {
            $this->upstreamStatus === 429 => 'AI の利用が混み合っています。1 分ほど待ってから、もう一度お試しください。',
            $this->upstreamStatus >= 500 => 'AI が一時的に応答していません。少し待ってから、もう一度お試しください。',
            default => 'AI が応答できませんでした。時間をおいて、もう一度お試しください。',
        };
    }
}
