<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * AI 相談の 1 日の送信回数を超えた(HTTP 429)。フォームからの操作では AI 相談の画面へ戻して理由を表示する。
 */
final class DailyMessageLimitExceededException extends HttpException
{
    public function __construct()
    {
        parent::__construct(429, '本日の利用上限に達しました。明日 0:00 以降に、もう一度ご利用ください。');
    }

    public function render(Request $request): RedirectResponse|false
    {
        if ($request->expectsJson()) {
            return false;
        }

        return redirect()->route('ai-chat.index')->with('error', $this->getMessage());
    }
}
