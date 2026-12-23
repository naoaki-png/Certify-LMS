<?php

declare(strict_types=1);

namespace App\Services\Contracts;

use App\Exceptions\AiChat\GeminiException;
use App\Exceptions\AiChat\GeminiNotConfiguredException;
use App\Services\Gemini\GeminiReply;

/**
 * Gemini に文章を送り、回答を受け取るクライアント。テストでは差し替えて Gemini に接続しない。
 */
interface GeminiClientContract
{
    /**
     * @param list<array{role: 'user'|'model', text: string}> $messages 古い順のやり取り。最後が今回の質問
     * @param int|null $timeout 1 回の通信を待つ秒数。null なら設定の値
     *
     * @throws GeminiNotConfiguredException API キーが未設定
     * @throws GeminiException 通信の失敗・Gemini 側のエラー・空の回答
     */
    public function generate(string $systemPrompt, array $messages, ?int $timeout = null): GeminiReply;
}
