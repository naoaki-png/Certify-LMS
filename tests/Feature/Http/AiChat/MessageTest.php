<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

use App\Exceptions\AiChat\GeminiException;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Certification;
use App\Models\Chapter;
use App\Models\Enrollment;
use App\Models\Part;
use App\Models\Section;
use App\Models\User;
use App\Services\Contracts\GeminiClientContract;
use App\Services\Gemini\GeminiReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/**
 * 質問の送信: AI に渡す内容・失敗時の動き・1 日の上限・タイトルの自動生成。
 */
#[Group('external')]
class MessageTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    private AiChatConversation $conversation;

    /** @var list<array{system: string, messages: list<array{role: string, text: string}>}> Gemini に渡された内容 */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['ai-chat.auto_title' => false]);
        $this->student = User::factory()->student()->inProgress()->create();
        $this->conversation = AiChatConversation::factory()->forUser($this->student)->create();
    }

    /**
     * 呼ばれるたびに順番に返す(最後の 1 つは繰り返す)。
     */
    private function geminiReturns(string|Throwable ...$replies): void
    {
        $this->mock(GeminiClientContract::class)->shouldReceive('generate')
            ->andReturnUsing(function (string $system, array $messages) use (&$replies) {
                $this->sent[] = ['system' => $system, 'messages' => $messages];
                $reply = count($replies) > 1 ? array_shift($replies) : $replies[0];

                return $reply instanceof Throwable ? throw $reply : new GeminiReply($reply, 'gemini-test', 11, 22, 333);
            });
    }

    private function send(string $content = '質問です'): TestResponse
    {
        return $this->actingAs($this->student)
            ->postJson(route('ai-chat.conversations.messages.store', $this->conversation), ['content' => $content]);
    }

    public function test_saves_and_returns_answer_with_metadata_recorded_only_in_database(): void
    {
        $this->geminiReturns('回答です');

        $this->send()->assertCreated()
            ->assertJsonPath('user_message.content', '質問です')
            ->assertJsonPath('assistant_message.content', '回答です')
            ->assertJsonPath('assistant_message.status', 'completed')
            ->assertJsonPath('conversation.id', $this->conversation->id)
            ->assertJsonMissingPath('assistant_message.output_tokens');

        $this->assertDatabaseHas('ai_chat_messages', [
            'role' => 'assistant', 'model' => 'gemini-test', 'input_tokens' => 11, 'output_tokens' => 22, 'response_time_ms' => 333,
        ]);
    }

    public function test_content_is_required_and_up_to_2000_characters(): void
    {
        $this->geminiReturns('回答');

        $this->send('')->assertUnprocessable();
        $this->send(str_repeat('あ', 2001))->assertUnprocessable();
        $this->assertSame([], $this->sent);
        $this->send(str_repeat('あ', 2000))->assertCreated();
    }

    public function test_history_passes_recent_messages_and_excludes_failed_exchanges(): void
    {
        config(['ai-chat.history_limit' => 4]);
        $add = fn (string $state, ?string $text = null) => AiChatMessage::factory()->forConversation($this->conversation)->{$state}(...($text === null ? [] : [$text]))->create();
        foreach ([1, 2, 3] as $i) {
            $add('question', "質問{$i}");
            $add('answer', "回答{$i}");
        }
        $add('question', '失敗した質問');
        $add('failed');
        $this->geminiReturns('回答');

        $this->send('今回の質問')->assertCreated();

        $this->assertSame([
            ['role' => 'user', 'text' => '質問2'],
            ['role' => 'model', 'text' => '回答2'],
            ['role' => 'user', 'text' => '質問3'],
            ['role' => 'model', 'text' => '回答3'],
            ['role' => 'user', 'text' => '今回の質問'],
        ], $this->sent[0]['messages']);
    }

    public function test_section_headings_are_passed_without_body(): void
    {
        $certification = Certification::factory()->published()->create(['name' => '基本情報']);
        $part = Part::factory()->forCertification($certification)->published()->create(['title' => 'アルゴリズム']);
        $chapter = Chapter::factory()->forPart($part)->published()->create(['title' => '探索']);
        $section = Section::factory()->forChapter($chapter)->published()->withBody('教材の本文')->create(['title' => '二分探索']);
        $this->conversation->update(['section_id' => $section->id]);
        $this->geminiReturns('回答');

        $this->send()->assertCreated();

        foreach (['基本情報', 'アルゴリズム', '探索', '二分探索'] as $heading) {
            $this->assertStringContainsString(': '.$heading, $this->sent[0]['system']);
        }
        $this->assertStringNotContainsString('教材の本文', $this->sent[0]['system']);
    }

    public function test_certification_is_passed_unless_enrollment_failed(): void
    {
        $certification = Certification::factory()->published()->create(['name' => '応用情報']);
        $enrollment = Enrollment::factory()->learning()->create(['user_id' => $this->student->id, 'certification_id' => $certification->id]);
        $this->conversation->update(['enrollment_id' => $enrollment->id]);
        $this->geminiReturns('回答');

        $this->send()->assertCreated();
        $enrollment->update(['status' => 'failed']);
        $this->send()->assertCreated();

        $this->assertStringContainsString('学習中の資格: 応用情報', $this->sent[0]['system']);
        $this->assertStringNotContainsString('応用情報', $this->sent[1]['system']);
    }

    public function test_failure_keeps_question_and_can_be_resent(): void
    {
        $this->geminiReturns(new GeminiException('HTTP 503 UNAVAILABLE', 503), '2 回目の回答');

        $this->send()->assertStatus(502)->assertJsonPath('upstream_status', 503);
        $this->assertDatabaseHas('ai_chat_messages', ['role' => 'user', 'content' => '質問です', 'status' => 'completed']);
        $this->assertDatabaseHas('ai_chat_messages', ['role' => 'assistant', 'status' => 'error', 'error_detail' => 'HTTP 503 UNAVAILABLE']);

        $this->send()->assertCreated();
        $this->assertDatabaseCount('ai_chat_messages', 4);
        $this->assertCount(1, $this->sent[1]['messages']);
    }

    public function test_unexpected_error_does_not_leave_pending_message(): void
    {
        $this->geminiReturns(new RuntimeException('想定外'));

        $this->send()->assertStatus(500);

        $this->assertDatabaseMissing('ai_chat_messages', ['status' => 'pending']);
    }

    public function test_without_api_key_tells_that_ai_chat_is_unavailable(): void
    {
        config(['ai-chat.gemini.api_key' => null]);

        $this->send()->assertCreated()
            ->assertJsonPath('assistant_message.status', 'error')
            ->assertJsonPath('assistant_message.content', 'AI 相談は現在利用できません。');
    }

    public function test_daily_limit_counts_failures_and_resets_at_midnight_in_japan(): void
    {
        config(['ai-chat.daily_message_limit' => 2]);
        $this->geminiReturns(new GeminiException('timeout'), '回答');
        $this->travelTo(now('Asia/Tokyo')->setTime(23, 59, 0));

        $this->send()->assertStatus(502);
        $this->send()->assertCreated();
        $this->send()->assertStatus(429);
        $this->assertDatabaseCount('ai_chat_messages', 4);

        $this->travel(1)->minutes();
        $this->send()->assertCreated();
    }

    public function test_daily_limit_is_shared_across_conversations_but_not_students(): void
    {
        config(['ai-chat.daily_message_limit' => 1]);
        $this->geminiReturns('回答');
        $this->send()->assertCreated();

        // 会話を削除しても回数は戻らない
        $this->conversation->delete();
        $this->conversation = AiChatConversation::factory()->forUser($this->student)->create();
        $this->send()->assertStatus(429);

        $this->followingRedirects()->actingAs($this->student)
            ->post(route('ai-chat.conversations.store'), ['message' => '最初の質問'])
            ->assertOk()->assertSee('本日の利用上限に達しました');
        $this->assertDatabaseCount('ai_chat_conversations', 1);

        $this->student = User::factory()->student()->inProgress()->create();
        $this->conversation = AiChatConversation::factory()->forUser($this->student)->create();
        $this->send()->assertCreated();
    }

    public function test_title_is_generated_after_first_answer_without_using_daily_limit(): void
    {
        config(['ai-chat.auto_title' => true, 'ai-chat.daily_message_limit' => 2]);
        $this->geminiReturns('回答1', '「二分探索の計算量」', '回答2');

        $this->send()->assertJsonPath('conversation.title', '二分探索の計算量');
        $this->send()->assertCreated()->assertJsonPath('conversation.title', '二分探索の計算量');

        $this->assertCount(3, $this->sent);
    }

    public function test_title_stays_provisional_when_generation_fails(): void
    {
        config(['ai-chat.auto_title' => true]);
        $this->geminiReturns('回答1', new GeminiException('timeout'), '回答2');

        $this->send('二分探索とは?')->assertCreated()->assertJsonPath('conversation.title', '二分探索とは?');
        $this->send()->assertCreated();

        // 付け直すのは最初の応答のときだけ
        $this->assertCount(3, $this->sent);
        $this->assertSame('二分探索とは?', $this->conversation->fresh()->title);
    }

    public function test_title_is_not_generated_when_disabled_or_edited(): void
    {
        $this->geminiReturns('回答');
        $this->send()->assertCreated();

        config(['ai-chat.auto_title' => true]);
        $this->conversation = AiChatConversation::factory()->forUser($this->student)->titled('自分で付けた')->create();
        $this->send()->assertCreated()->assertJsonPath('conversation.title', '自分で付けた');

        $this->assertCount(2, $this->sent);
    }
}
