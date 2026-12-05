<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\QaReply;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * 質問掲示板への回答(スレッドの投稿者宛)。
 */
final class QaReplyReceived extends BusinessNotification
{
    private readonly string $threadId;

    private readonly string $threadTitle;

    private readonly string $replierName;

    private readonly string $preview;

    public function __construct(QaReply $reply, User $replier)
    {
        $this->threadId = $reply->qa_thread_id;
        $this->threadTitle = $reply->qaThread->title;
        $this->replierName = $replier->name;
        $this->preview = Str::limit($reply->body, 80);
    }

    public function notificationType(): string
    {
        return 'qa_reply_received';
    }

    public function title(): string
    {
        return "質問「{$this->threadTitle}」に {$this->replierName} さんが回答しました";
    }

    public function message(): string
    {
        return $this->preview;
    }

    public function mailSubject(): string
    {
        return '質問への回答がありました';
    }

    public function target(User $notifiable): array
    {
        return ['qa-board.show', ['thread' => $this->threadId]];
    }
}
