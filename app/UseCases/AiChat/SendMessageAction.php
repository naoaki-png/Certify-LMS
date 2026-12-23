<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Exceptions\AiChat\AiChatResponseFailedException;
use App\Exceptions\AiChat\DailyMessageLimitExceededException;
use App\Exceptions\AiChat\GeminiException;
use App\Exceptions\AiChat\GeminiNotConfiguredException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Services\AiChat\DailyMessageLimiter;
use App\Services\AiChat\PromptBuilder;
use App\Services\AiChat\TitleGenerator;
use App\Services\Contracts\GeminiClientContract;
use App\Services\Gemini\GeminiReply;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 質問を保存してから AI に送り、回答を保存するユースケース。
 *
 * AI が失敗しても質問が残るよう、先に保存する。AI の回答を待つ間 DB をロックしないよう、通信はトランザクションの外で行う。
 */
final class SendMessageAction
{
    private const PROVISIONAL_TITLE_LENGTH = 30;

    public function __construct(
        private readonly DailyMessageLimiter $limiter,
        private readonly PromptBuilder $prompt,
        private readonly GeminiClientContract $gemini,
        private readonly TitleGenerator $titles,
    ) {}

    /**
     * @return array{user: AiChatMessage, assistant: AiChatMessage}
     *
     * @throws DailyMessageLimitExceededException 1 日の上限を超えた(質問は保存しない)
     * @throws AiChatResponseFailedException AI の回答を得られなかった(質問とエラーは保存済み)
     */
    public function __invoke(AiChatConversation $conversation, string $content): array
    {
        $this->limiter->consume($conversation->user);

        $history = $this->prompt->history($conversation);
        [$question, $answer] = $this->savePendingExchange($conversation, $content);

        try {
            $reply = $this->gemini->generate(
                $this->prompt->systemPrompt($conversation),
                [...$history, ['role' => 'user', 'text' => $content]],
            );
        } catch (GeminiNotConfiguredException $e) {
            // 送り直しても直らないので、通信の失敗とは分けて「利用できない」と案内する
            $this->saveFailure($answer, $e);

            return ['user' => $question, 'assistant' => $answer];
        } catch (GeminiException $e) {
            $this->saveFailure($answer, $e);

            throw new AiChatResponseFailedException($e);
        } catch (Throwable $e) {
            // 想定外の失敗でも「応答待ち」のまま残さない
            $this->saveFailure($answer, new GeminiException('想定外のエラー: '.$e::class, previous: $e));

            throw $e;
        }

        $this->saveReply($answer, $reply);

        if ($this->isFirstReply($conversation)) {
            $this->titles->generate($conversation, $content, $reply->text);
        }

        $conversation->refresh();

        return ['user' => $question, 'assistant' => $answer];
    }

    /**
     * @return array{0: AiChatMessage, 1: AiChatMessage}
     */
    private function savePendingExchange(AiChatConversation $conversation, string $content): array
    {
        return DB::transaction(function () use ($conversation, $content) {
            $isFirstQuestion = ! $conversation->messages()->exists();

            $question = $conversation->messages()->create([
                'role' => AiChatMessageRole::User,
                'status' => AiChatMessageStatus::Completed,
                'content' => $content,
            ]);
            $answer = $conversation->messages()->create([
                'role' => AiChatMessageRole::Assistant,
                'status' => AiChatMessageStatus::Pending,
                'content' => '',
            ]);

            $conversation->last_message_at = now();
            if ($isFirstQuestion && $conversation->is_title_provisional) {
                $conversation->title = Str::limit(Str::squish($content), self::PROVISIONAL_TITLE_LENGTH);
            }
            $conversation->save();

            return [$question, $answer];
        });
    }

    private function saveReply(AiChatMessage $answer, GeminiReply $reply): void
    {
        $answer->update([
            'status' => AiChatMessageStatus::Completed,
            'content' => $reply->text,
            'model' => $reply->model,
            'input_tokens' => $reply->inputTokens,
            'output_tokens' => $reply->outputTokens,
            'response_time_ms' => $reply->responseTimeMs,
        ]);
    }

    private function saveFailure(AiChatMessage $answer, GeminiException $e): void
    {
        $answer->update([
            'status' => AiChatMessageStatus::Error,
            'content' => $e->userMessage(),
            'error_detail' => Str::limit($e->getMessage(), 250),
        ]);

        // 質問の内容は記録しない
        Log::channel('ai-chat')->error('ai_chat.reply_failed', [
            'message_id' => $answer->id,
            'upstream_status' => $e->upstreamStatus,
            'error' => $e->getMessage(),
        ]);
    }

    private function isFirstReply(AiChatConversation $conversation): bool
    {
        return $conversation->is_title_provisional
            && $conversation->messages()
                ->where('role', AiChatMessageRole::Assistant->value)
                ->where('status', AiChatMessageStatus::Completed->value)
                ->count() === 1;
    }
}
