<?php

declare(strict_types=1);

namespace App\Services\Gemini;

use App\Exceptions\AiChat\GeminiException;
use App\Exceptions\AiChat\GeminiNotConfiguredException;
use App\Services\Contracts\GeminiClientContract;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 本物の Gemini API(generateContent)に接続するクライアント。
 *
 * 再試行するのは Gemini 側の一時的な不調(5xx)だけ。429 はすぐに送り直しても失敗し、
 * タイムアウトは受講生をさらに待たせるため、どちらも再試行しない。
 */
final class GeminiClient implements GeminiClientContract
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const MAX_ATTEMPTS = 3; // 最初の 1 回 + 再試行 2 回

    private const RETRY_WAIT_MS = 500;

    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $model,
        private readonly int $timeout,
    ) {}

    public function generate(string $systemPrompt, array $messages, ?int $timeout = null): GeminiReply
    {
        if (blank($this->apiKey)) {
            throw new GeminiNotConfiguredException;
        }

        $startedAt = hrtime(true);
        $response = $this->send($systemPrompt, $messages, $timeout ?? $this->timeout);
        $responseTimeMs = intdiv(hrtime(true) - $startedAt, 1_000_000);

        if ($response->failed()) {
            throw new GeminiException(
                trim('HTTP '.$response->status().' '.$response->json('error.status')),
                $response->status(),
            );
        }

        return new GeminiReply(
            text: $this->extractText($response),
            model: (string) ($response->json('modelVersion') ?? $this->model),
            inputTokens: $response->json('usageMetadata.promptTokenCount'),
            outputTokens: $response->json('usageMetadata.candidatesTokenCount'),
            responseTimeMs: $responseTimeMs,
        );
    }

    /**
     * @param list<array{role: 'user'|'model', text: string}> $messages
     */
    private function send(string $systemPrompt, array $messages, int $timeout): Response
    {
        try {
            // キーは URL に付けるとログに残りやすいので、ヘッダーで渡す
            return Http::withHeaders(['x-goog-api-key' => $this->apiKey])
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout($timeout)
                ->retry(
                    self::MAX_ATTEMPTS,
                    self::RETRY_WAIT_MS,
                    fn (Throwable $e) => $e instanceof RequestException && $e->response->serverError(),
                    throw: false,
                )
                ->post(self::BASE_URL.$this->model.':generateContent', [
                    'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
                    'contents' => array_map(
                        fn (array $message) => ['role' => $message['role'], 'parts' => [['text' => $message['text']]]],
                        $messages,
                    ),
                ]);
        } catch (ConnectionException $e) {
            throw new GeminiException('Gemini に接続できないか、時間内に応答がありませんでした。', previous: $e);
        }
    }

    private function extractText(Response $response): string
    {
        $text = collect($response->json('candidates.0.content.parts') ?? [])
            ->reject(fn (array $part) => $part['thought'] ?? false)
            ->pluck('text')
            ->implode('');

        if (trim($text) === '') {
            // 安全性の判定で止められたときなど。理由は blockReason か finishReason に入る
            $reason = $response->json('promptFeedback.blockReason') ?? $response->json('candidates.0.finishReason') ?? '不明';

            throw new GeminiException('回答が空でした(理由: '.$reason.')');
        }

        return trim($text);
    }
}
