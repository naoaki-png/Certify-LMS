<?php

declare(strict_types=1);

namespace Tests\Feature\Http\AiChat;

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
use Tests\TestCase;

/**
 * 会話の作成・再開・表示・タイトル編集・削除と、権限。
 */
class ConversationTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    private function sectionFor(?User $student): Section
    {
        $certification = Certification::factory()->published()->create();
        if ($student !== null) {
            Enrollment::factory()->learning()->create(['user_id' => $student->id, 'certification_id' => $certification->id]);
        }
        $part = Part::factory()->forCertification($certification)->published()->create();
        $chapter = Chapter::factory()->forPart($part)->published()->create();

        return Section::factory()->forChapter($chapter)->published()->create(['title' => '二分探索']);
    }

    public function test_index_shows_empty_state_or_resumes_latest_conversation(): void
    {
        $student = $this->student();
        $this->actingAs($student)->get(route('ai-chat.index'))->assertOk()->assertSee('まだ相談履歴はありません');

        $latest = AiChatConversation::factory()->forUser($student)->create(['last_message_at' => now()]);
        AiChatConversation::factory()->forUser($student)->create(['last_message_at' => now()->subDay()]);
        AiChatConversation::factory()->create(['last_message_at' => now()->addMinute()]);

        $this->actingAs($student)->get(route('ai-chat.index'))->assertRedirect(route('ai-chat.conversations.show', $latest));
    }

    public function test_widget_reuses_conversation_of_same_section(): void
    {
        $student = $this->student();
        $section = $this->sectionFor($student);

        $first = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'section_id' => $section->id])
            ->assertCreated()->json('conversation.id');
        $second = $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget', 'section_id' => $section->id])
            ->assertOk()->json('conversation.id');

        $this->assertSame($first, $second);
        $this->assertDatabaseCount('ai_chat_conversations', 1);
        $this->assertSame($student->enrollments()->value('id'), AiChatConversation::query()->value('enrollment_id'));
    }

    public function test_conversations_without_section_are_created_each_time(): void
    {
        $student = $this->student();

        foreach ([1, 2] as $_) {
            $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['source' => 'widget'])->assertCreated();
        }

        $this->assertDatabaseCount('ai_chat_conversations', 2);
    }

    public function test_cannot_start_from_section_student_cannot_view(): void
    {
        $student = $this->student();
        $draft = $this->sectionFor($student);
        $draft->update(['status' => 'draft']);

        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['section_id' => $draft->id])->assertNotFound();
        $this->actingAs($student)->postJson(route('ai-chat.conversations.store'), ['section_id' => $this->sectionFor(null)->id])->assertForbidden();
        $this->assertDatabaseCount('ai_chat_conversations', 0);
    }

    public function test_full_screen_form_creates_conversation_with_first_question(): void
    {
        $this->mock(GeminiClientContract::class)->shouldReceive('generate')
            ->andReturn(new GeminiReply('回答です', 'gemini-test', 1, 2, 3), new GeminiReply('付けた見出し', 'gemini-test', 1, 2, 3));
        $student = $this->student();

        $response = $this->actingAs($student)->post(route('ai-chat.conversations.store'), ['source' => 'full-screen', 'message' => '最初の質問です']);

        $conversation = AiChatConversation::query()->sole();
        $response->assertRedirect(route('ai-chat.conversations.show', $conversation));
        $this->get(route('ai-chat.conversations.show', $conversation))->assertOk()->assertSeeInOrder(['付けた見出し', '最初の質問です', '回答です']);
    }

    public function test_message_list_exists_even_without_messages(): void
    {
        $student = $this->student();
        $conversation = AiChatConversation::factory()->forUser($student)->create();

        // JS は一覧の要素が無いと送信できない
        $this->actingAs($student)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()->assertSee('まだメッセージはありません')->assertSee('data-message-list', false);
    }

    public function test_operation_metadata_is_not_shown_to_student(): void
    {
        $student = $this->student();
        $conversation = AiChatConversation::factory()->forUser($student)->create();
        AiChatMessage::factory()->forConversation($conversation)->question('質問')->create();
        AiChatMessage::factory()->forConversation($conversation)->answer('回答')->create(['output_tokens' => 9876, 'response_time_ms' => 54300]);

        $this->actingAs($student)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()->assertSee('回答')->assertDontSee('9,876')->assertDontSee('54.3 s');
        $this->actingAs($student)->getJson(route('ai-chat.conversations.show', $conversation))
            ->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonMissingPath('messages.1.output_tokens')
            ->assertJsonMissingPath('messages.1.response_time_ms')
            ->assertJsonMissingPath('messages.1.model');
    }

    public function test_answer_html_is_escaped(): void
    {
        $student = $this->student();
        $conversation = AiChatConversation::factory()->forUser($student)->create();
        AiChatMessage::factory()->forConversation($conversation)->answer('<img src=x onerror=alert(1)>')->create();

        $this->actingAs($student)->get(route('ai-chat.conversations.show', $conversation))
            ->assertOk()->assertDontSee('<img src=x', false)->assertSee('&lt;img src=x', false);
    }

    public function test_title_can_be_edited_up_to_100_characters(): void
    {
        $student = $this->student();
        $conversation = AiChatConversation::factory()->forUser($student)->create();
        $url = route('ai-chat.conversations.update', $conversation);

        $this->actingAs($student)->patch($url, ['title' => str_repeat('あ', 100)])->assertRedirect(route('ai-chat.conversations.show', $conversation));
        $this->assertFalse($conversation->fresh()->is_title_provisional);

        $this->actingAs($student)->patch($url, ['title' => str_repeat('あ', 101)])->assertSessionHasErrors('title');
        $this->actingAs($student)->patch($url, ['title' => ''])->assertSessionHasErrors('title');
    }

    public function test_destroy_deletes_messages_too(): void
    {
        $student = $this->student();
        $conversation = AiChatConversation::factory()->forUser($student)->create();
        AiChatMessage::factory()->forConversation($conversation)->create();

        $this->actingAs($student)->delete(route('ai-chat.conversations.destroy', $conversation))->assertRedirect(route('ai-chat.index'));

        $this->assertDatabaseCount('ai_chat_conversations', 0);
        $this->assertDatabaseCount('ai_chat_messages', 0);
    }

    public function test_other_student_gets_403(): void
    {
        $this->assertForbiddenFor($this->student());
        $this->assertDatabaseCount('ai_chat_conversations', 1);
    }

    /**
     * 会話の持ち主であっても、学習中でなければ使えない。
     */
    public function test_coach_admin_and_non_learning_student_get_403(): void
    {
        foreach ([
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ] as $user) {
            $this->actingAs($user)->get(route('ai-chat.index'))->assertForbidden();
            $this->actingAs($user)->postJson(route('ai-chat.conversations.store'))->assertForbidden();
            $this->assertForbiddenFor($user, AiChatConversation::factory()->forUser($user)->create());
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('ai-chat.index'))->assertRedirect(route('login'));
    }

    private function assertForbiddenFor(User $user, ?AiChatConversation $conversation = null): void
    {
        $this->mock(GeminiClientContract::class)->shouldNotReceive('generate');
        $conversation ??= AiChatConversation::factory()->create();

        $this->actingAs($user)->get(route('ai-chat.conversations.show', $conversation))->assertForbidden();
        $this->actingAs($user)->patch(route('ai-chat.conversations.update', $conversation), ['title' => '変更'])->assertForbidden();
        $this->actingAs($user)->delete(route('ai-chat.conversations.destroy', $conversation))->assertForbidden();
        $this->actingAs($user)->postJson(route('ai-chat.conversations.messages.store', $conversation), ['content' => '質問'])->assertForbidden();
    }
}
