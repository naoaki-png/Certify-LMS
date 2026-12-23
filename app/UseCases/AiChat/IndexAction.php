<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Models\AiChatConversation;
use App\Models\User;

/**
 * 受講生が最後にやり取りした会話を返すユースケース。履歴が無ければ null。
 */
final class IndexAction
{
    public function __invoke(User $student): ?AiChatConversation
    {
        return $student->aiChatConversations()
            ->latest('last_message_at')
            ->latest('id')
            ->first();
    }
}
