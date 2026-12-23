<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiChatMessageRole;
use App\Enums\AiChatMessageStatus;
use Database\Factories\AiChatMessageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * AI 相談の 1 発言(受講生の質問、または AI の回答)。
 *
 * `model` / `input_tokens` / `output_tokens` / `response_time_ms` は運用の記録で、受講生には表示しない。
 *
 * 関連: AiChatConversation(会話)
 */
class AiChatMessage extends Model
{
    /** @use HasFactory<AiChatMessageFactory> */
    use HasFactory, HasUlids;

    /** 受講生の画面に渡してよい列。運用の記録は含めない */
    public const VISIBLE_COLUMNS = [
        'id',
        'ai_chat_conversation_id',
        'role',
        'status',
        'content',
        'created_at',
        'updated_at',
    ];

    protected $fillable = [
        'ai_chat_conversation_id',
        'role',
        'status',
        'content',
        'error_detail',
        'model',
        'input_tokens',
        'output_tokens',
        'response_time_ms',
    ];

    protected $casts = [
        'role' => AiChatMessageRole::class,
        'status' => AiChatMessageStatus::class,
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'response_time_ms' => 'integer',
    ];

    /**
     * @return BelongsTo<AiChatConversation, $this>
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AiChatConversation::class, 'ai_chat_conversation_id');
    }
}
