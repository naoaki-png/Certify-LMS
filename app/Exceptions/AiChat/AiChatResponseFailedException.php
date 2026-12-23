<?php

declare(strict_types=1);

namespace App\Exceptions\AiChat;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * AI の回答を得られなかった(HTTP 502)。質問とエラーのメッセージは保存済み。
 */
final class AiChatResponseFailedException extends HttpException
{
    public function __construct(private readonly GeminiException $cause)
    {
        parent::__construct(502, $cause->userMessage(), $cause);
    }

    public function render(Request $request): JsonResponse|false
    {
        if (! $request->expectsJson()) {
            return false;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'upstream_status' => $this->cause->upstreamStatus,
        ], $this->getStatusCode());
    }
}
