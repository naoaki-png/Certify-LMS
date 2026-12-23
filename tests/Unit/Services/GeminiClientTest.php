<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\AiChat\GeminiException;
use App\Exceptions\AiChat\GeminiNotConfiguredException;
use App\Services\Gemini\GeminiClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 本物の Gemini クライアント(S-A-02)。HTTP の応答を差し替えて、Gemini には接続しない。
 */
#[Group('external')]
class GeminiClientTest extends TestCase
{
    private const MESSAGES = [
        ['role' => 'user', 'text' => '前の質問'],
        ['role' => 'model', 'text' => '前の回答'],
        ['role' => 'user', 'text' => '今回の質問'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    private function client(?string $key = 'test-key'): GeminiClient
    {
        return new GeminiClient($key, 'gemini-test', 30);
    }

    /**
     * @return array<string, mixed>
     */
    private function success(string $text = '回答です'): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => '考え中', 'thought' => true], ['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 34],
            'modelVersion' => 'gemini-test-001',
        ];
    }

    public function test_sends_prompt_and_history_and_returns_reply(): void
    {
        Http::fake(['*' => Http::response($this->success())]);

        $reply = $this->client()->generate('システム指示', self::MESSAGES);

        $this->assertSame('回答です', $reply->text);
        $this->assertSame('gemini-test-001', $reply->model);
        $this->assertSame([12, 34], [$reply->inputTokens, $reply->outputTokens]);
        $this->assertGreaterThanOrEqual(0, $reply->responseTimeMs);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://generativelanguage.googleapis.com/v1beta/models/gemini-test:generateContent'
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && $request['systemInstruction']['parts'][0]['text'] === 'システム指示'
            && array_column($request['contents'], 'role') === ['user', 'model', 'user']
            && $request['contents'][2]['parts'][0]['text'] === '今回の質問');
    }

    public function test_retries_server_error_and_succeeds(): void
    {
        Http::fakeSequence()->push([], 503)->push([], 500)->push($this->success('3 回目の回答'));

        $this->assertSame('3 回目の回答', $this->client()->generate('指示', self::MESSAGES)->text);
        Http::assertSentCount(3);
    }

    public function test_gives_up_after_two_retries(): void
    {
        Http::fake(['*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);

        $e = $this->catchFailure();

        $this->assertSame(503, $e->upstreamStatus);
        $this->assertSame('HTTP 503 UNAVAILABLE', $e->getMessage());
        Http::assertSentCount(3);
    }

    #[DataProvider('attemptsByStatus')]
    public function test_retries_only_server_errors(int $status, int $attempts): void
    {
        Http::fake(['*' => Http::response([], $status)]);

        $this->assertSame($status, $this->catchFailure()->upstreamStatus);
        Http::assertSentCount($attempts);
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function attemptsByStatus(): array
    {
        return [
            '400 不正なリクエスト' => [400, 1],
            '429 混雑' => [429, 1],
            '499(4xx の上端)' => [499, 1],
            '500(5xx の下端)' => [500, 3],
            '599(5xx の上端)' => [599, 3],
        ];
    }

    public function test_does_not_retry_timeout(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('timed out');
        });

        $this->assertNull($this->catchFailure()->upstreamStatus);
        $this->assertSame(1, $attempts);
    }

    public function test_empty_answer_is_failure(): void
    {
        Http::fakeSequence()
            ->push(['promptFeedback' => ['blockReason' => 'SAFETY']])
            ->push($this->success(" \n"))
            ->push([]);

        $this->assertStringContainsString('SAFETY', $this->catchFailure()->getMessage());
        $this->assertStringContainsString('STOP', $this->catchFailure()->getMessage());
        $this->assertStringContainsString('不明', $this->catchFailure()->getMessage());
        Http::assertSentCount(3);
    }

    public function test_does_not_send_without_api_key(): void
    {
        Http::fake();

        foreach ([null, ''] as $key) {
            try {
                $this->client($key)->generate('指示', self::MESSAGES);
                $this->fail('例外が発生しませんでした。');
            } catch (GeminiNotConfiguredException $e) {
                $this->assertSame('AI 相談は現在利用できません。', $e->userMessage());
            }
        }

        Http::assertNothingSent();
    }

    private function catchFailure(): GeminiException
    {
        try {
            $this->client()->generate('指示', self::MESSAGES);
        } catch (GeminiException $e) {
            return $e;
        }

        $this->fail('GeminiException が発生しませんでした。');
    }
}
