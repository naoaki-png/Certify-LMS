<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\AiChatConversation;
use App\Models\User;

/**
 * AI 相談の会話に対する認可ポリシー。表示・編集・削除・送信のすべてを、会話の持ち主だけに許可する。
 *
 * 学習中でない受講生・コーチ・管理者は、ルートの `role:student` と `active-learning` Middleware が 403 にする。
 */
class AiChatConversationPolicy
{
    public function view(User $user, AiChatConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    public function update(User $user, AiChatConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    public function delete(User $user, AiChatConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    public function sendMessage(User $user, AiChatConversation $conversation): bool
    {
        return $this->isOwner($user, $conversation);
    }

    private function isOwner(User $user, AiChatConversation $conversation): bool
    {
        return $user->role === UserRole::Student
            && $conversation->user_id === $user->id;
    }
}
