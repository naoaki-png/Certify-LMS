<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * AI 相談メッセージの状態。受講生の質問は保存した時点で完了、AI の回答は 応答待ち → 完了 / エラー と変わる。
 */
enum AiChatMessageStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Error = 'error';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '応答待ち',
            self::Completed => '完了',
            self::Error => 'エラー',
        };
    }
}
