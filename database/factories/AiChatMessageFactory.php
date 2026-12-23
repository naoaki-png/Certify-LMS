<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiChatMessage>
 */
class AiChatMessageFactory extends Factory
{
    protected $model = AiChatMessage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ai_chat_conversation_id' => AiChatConversation::factory(),
            'role' => AiChatMessageRole::User->value,
            'status' => AiChatMessageStatus::Completed->value,
            'content' => '二分探索の計算量を教えてください。',
        ];
    }

    public function forConversation(AiChatConversation $conversation): static
    {
        return $this->state(fn () => ['ai_chat_conversation_id' => $conversation->id]);
    }

    public function question(string $content): static
    {
        return $this->state(fn () => ['role' => AiChatMessageRole::User->value, 'content' => $content]);
    }

    public function answer(string $content): static
    {
        return $this->state(fn () => [
            'role' => AiChatMessageRole::Assistant->value,
            'content' => $content,
            'model' => 'gemini-3.5-flash-lite',
            'input_tokens' => 320,
            'output_tokens' => 180,
            'response_time_ms' => 1800,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'role' => AiChatMessageRole::Assistant->value,
            'status' => AiChatMessageStatus::Error->value,
            'content' => 'AI が一時的に応答していません。少し待ってから、もう一度お試しください。',
            'error_detail' => 'HTTP 503 UNAVAILABLE',
        ]);
    }
}
