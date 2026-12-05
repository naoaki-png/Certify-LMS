<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ChatMessage;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * チャットの新着メッセージ(送信者を除くルームメンバー宛)。
 */
final class ChatMessageReceived extends BusinessNotification
{
    private readonly string $roomId;

    private readonly string $senderName;

    private readonly string $preview;

    public function __construct(ChatMessage $message, User $sender)
    {
        $this->roomId = $message->chat_room_id;
        $this->senderName = $sender->name;
        $this->preview = Str::limit($message->body, 80);
    }

    public function notificationType(): string
    {
        return 'chat_message_received';
    }

    public function title(): string
    {
        return "{$this->senderName} さんから新着メッセージがあります";
    }

    public function message(): string
    {
        return $this->preview;
    }

    public function mailSubject(): string
    {
        return '新着メッセージのお知らせ';
    }

    public function target(User $notifiable): array
    {
        return ['chat.show', ['room' => $this->roomId]];
    }
}
