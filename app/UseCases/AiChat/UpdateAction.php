<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;

/**
 * 受講生が会話のタイトルを編集するユースケース。編集した後は、AI が付け直さない。
 */
final class UpdateAction
{
    public function __invoke(AiChatConversation $conversation, string $title): AiChatConversation
    {
        $conversation->update(['title' => $title, 'is_title_provisional' => false]);

        return $conversation;
    }
}
