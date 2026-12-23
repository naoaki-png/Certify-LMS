<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 機能 OFF のときの動き。ルートは起動時に登録するため、アプリを作る前に環境変数を切り替える。
 */
class DisabledTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        $this->setEnabled('false');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->setEnabled('true');
    }

    public function test_routes_are_404_and_ui_is_hidden(): void
    {
        $student = User::factory()->student()->inProgress()->create();

        $this->actingAs($student)->get('/ai-chat')->assertNotFound();
        $this->actingAs($student)->postJson('/ai-chat/conversations')->assertNotFound();
        $this->actingAs($student)->get('/ai-chat/conversations/unknown')->assertNotFound();
        $this->actingAs($student)->get(route('notifications.index'))
            ->assertOk()->assertDontSee('data-ai-chat-widget', false)->assertDontSee('AI 相談');
    }

    private function setEnabled(string $value): void
    {
        putenv('AI_CHAT_ENABLED='.$value);
        $_ENV['AI_CHAT_ENABLED'] = $value;
        $_SERVER['AI_CHAT_ENABLED'] = $value;
    }
}
