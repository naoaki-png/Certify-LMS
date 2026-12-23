<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\AiChatConversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * サイドバーとウィジェットの出し分け。
 */
class WidgetTest extends TestCase
{
    use RefreshDatabase;

    private const WIDGET = 'data-ai-chat-widget';

    public function test_learning_student_sees_widget_except_on_ai_chat_pages(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $conversation = AiChatConversation::factory()->forUser($student)->create();

        $this->actingAs($student)->get(route('notifications.index'))
            ->assertOk()->assertSee(self::WIDGET, false)->assertSee(route('ai-chat.index'), false);
        $this->actingAs($student)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()->assertDontSee(self::WIDGET, false);
    }

    public function test_other_users_do_not_see_widget(): void
    {
        foreach ([
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ] as $user) {
            $this->actingAs($user)->get(route('notifications.index'))->assertOk()->assertDontSee(self::WIDGET, false);
        }
    }
}
