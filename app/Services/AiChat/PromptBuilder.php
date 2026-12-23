<?php

declare(strict_types=1);

namespace App\Services\AiChat;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;

/**
 * AI に渡す内容(システムプロンプト + 受講生の状況、直近のやり取り)を組み立てる。
 */
final class PromptBuilder
{
    /**
     * 教材から始めた会話は資格名と教材の見出し、それ以外は受講中の資格名を添える。教材の本文は渡さない。
     */
    public function systemPrompt(AiChatConversation $conversation): string
    {
        $context = $this->context($conversation);

        if ($context === []) {
            return config('ai-chat.system_prompt');
        }

        $lines = array_map(fn (string $label, string $value) => "- {$label}: {$value}", array_keys($context), $context);

        return config('ai-chat.system_prompt')."\n\n## 受講生の状況\n".implode("\n", $lines);
    }

    /**
     * 直近のやり取りを古い順に返す。AI が答えられなかった質問は、エラーの回答と一緒に除く。
     *
     * @return list<array{role: 'user'|'model', text: string}>
     */
    public function history(AiChatConversation $conversation): array
    {
        $limit = (int) config('ai-chat.history_limit');
        $history = [];
        $question = null;

        // 除く分を見込んで多めに読み、質問と回答がそろったものだけを残す
        $messages = AiChatMessage::query()
            ->where('ai_chat_conversation_id', $conversation->id)
            ->latest()
            ->latest('id')
            ->limit($limit * 2)
            ->get()
            ->reverse();

        foreach ($messages as $message) {
            if ($message->role === AiChatMessageRole::User) {
                $question = $message;

                continue;
            }

            if ($question !== null && $message->status === AiChatMessageStatus::Completed) {
                $history[] = ['role' => 'user', 'text' => $question->content];
                $history[] = ['role' => 'model', 'text' => $message->content];
            }

            $question = null;
        }

        // 上限が奇数でも質問から始まるよう、偶数件にそろえる
        $take = intdiv($limit, 2) * 2;

        return $take > 0 ? array_slice($history, -$take) : [];
    }

    /**
     * @return array<string, string>
     */
    private function context(AiChatConversation $conversation): array
    {
        $chapter = $conversation->section?->chapter;

        if ($chapter !== null) {
            return [
                '学習中の資格' => $chapter->part->certification->name,
                '閲覧中の教材(Part)' => $chapter->part->title,
                '閲覧中の教材(Chapter)' => $chapter->title,
                '閲覧中の教材(Section)' => $conversation->section->title,
            ];
        }

        // 画面のバッジ(context-badges)と同じ選び方
        $enrollment = $conversation->enrollment ?? $conversation->user->defaultEnrollment;

        if ($enrollment === null || $enrollment->status === EnrollmentStatus::Failed) {
            return [];
        }

        return ['学習中の資格' => $enrollment->certification->name];
    }
}
