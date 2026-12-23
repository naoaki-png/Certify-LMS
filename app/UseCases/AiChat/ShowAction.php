<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\AiChatMessage;

/**
 * 会話の画面に必要なデータを読み込むユースケース。運用の記録(トークン数など)は読み込まず、画面に出さない。
 */
final class ShowAction
{
    public function __invoke(AiChatConversation $conversation): AiChatConversation
    {
        return $conversation->load([
            'section',
            'enrollment.certification',
            'messages' => fn ($query) => $query->select(AiChatMessage::VISIBLE_COLUMNS),
        ]);
    }
}
