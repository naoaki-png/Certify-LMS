<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Exceptions\AiChat\GeminiException;
use App\Models\AiChatConversation;
use App\Services\Contracts\GeminiClientContract;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 会話のタイトルを AI に付けてもらう。失敗したら暫定タイトルのままにし、相談は止めない。
 */
final class TitleGenerator
{
    private const MAX_LENGTH = 100;

    public function __construct(private readonly GeminiClientContract $gemini) {}

    public function generate(AiChatConversation $conversation, string $question, string $answer): void
    {
        if (! config('ai-chat.auto_title')) {
            return;
        }

        try {
            $reply = $this->gemini->generate(
                config('ai-chat.title_prompt'),
                [['role' => 'user', 'text' => "質問:\n{$question}\n\n回答:\n{$answer}"]],
                config('ai-chat.gemini.title_timeout'),
            );
        } catch (GeminiException $e) {
            Log::channel('ai-chat')->warning('ai_chat.title_failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        // 前後の飾り(かぎかっこや Markdown の記号)を取り除く。trim() は日本語の文字を壊すので使わない
        $title = Str::substr(preg_replace('/^[\s"「」『』#*]+|[\s"「」『』#*]+$/u', '', Str::squish($reply->text)), 0, self::MAX_LENGTH);

        if ($title === '') {
            return;
        }

        // 待っている間に受講生が編集していたら、上書きしない
        AiChatConversation::query()
            ->whereKey($conversation->id)
            ->where('is_title_provisional', true)
            ->update(['title' => $title, 'is_title_provisional' => false]);
    }
}
