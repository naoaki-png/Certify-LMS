<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AiChatMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AI 相談の 1 発言。モデル名・トークン数・応答時間は運用の記録なので返さない。
 *
 * @mixin AiChatMessage
 */
class AiChatMessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role->value,
            'status' => $this->status->value,
            'content' => $this->content,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
