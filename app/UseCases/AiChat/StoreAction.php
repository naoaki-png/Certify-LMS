<?php

declare(strict_types=1);

namespace App\UseCases\AiChat;

use App\Enums\CertificationStatus;
use App\Enums\EnrollmentStatus;
use App\Exceptions\AiChat\AiChatResponseFailedException;
use App\Exceptions\AiChat\DailyMessageLimitExceededException;
use App\Models\AiChatConversation;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use App\Services\AiChat\DailyMessageLimiter;
use Illuminate\Support\Facades\Gate;

/**
 * 会話を始めるユースケース。同じ教材の会話があれば、新しく作らずにそれを返す。
 *
 * 最初の質問があれば続けて送る。AI が失敗しても会話と質問は残し、会話の画面でエラーを見せる。
 */
final class StoreAction
{
    public function __construct(
        private readonly DailyMessageLimiter $limiter,
        private readonly SendMessageAction $sendMessage,
    ) {}

    /**
     * @throws DailyMessageLimitExceededException 最初の質問を送れない(会話も作らない)
     */
    public function __invoke(User $student, ?string $sectionId, ?string $message): AiChatConversation
    {
        if ($message !== null) {
            $this->limiter->ensureAvailable($student);
        }

        $conversation = $sectionId !== null
            ? $this->startFromSection($student, $sectionId)
            : $student->aiChatConversations()->create($this->attributes($this->defaultEnrollment($student)));

        if ($message !== null) {
            try {
                ($this->sendMessage)($conversation, $message);
            } catch (AiChatResponseFailedException) {
                // エラーのメッセージは保存済み。会話の画面に表示される
            }
        }

        return $conversation;
    }

    /**
     * 教材の画面と同じ条件で確かめる。非公開の教材は 404、受講していない資格の教材は 403。
     */
    private function startFromSection(User $student, string $sectionId): AiChatConversation
    {
        $section = Section::query()
            ->published()
            ->whereHas('chapter.part.certification', fn ($query) => $query->where('status', CertificationStatus::Published->value))
            ->with('chapter.part')
            ->findOrFail($sectionId);

        Gate::forUser($student)->authorize('learning.section.view', $section);

        $enrollment = $student->enrollments()
            ->where('certification_id', $section->chapter->part->certification_id)
            ->where('status', '!=', EnrollmentStatus::Failed->value)
            ->first();

        // 同時に始めても、DB の UNIQUE 制約と合わせて 1 つになる
        return $student->aiChatConversations()->firstOrCreate(
            ['section_id' => $section->id],
            $this->attributes($enrollment),
        );
    }

    private function defaultEnrollment(User $student): ?Enrollment
    {
        $enrollment = $student->defaultEnrollment;

        return $enrollment?->status === EnrollmentStatus::Failed ? null : $enrollment;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(?Enrollment $enrollment): array
    {
        return [
            'enrollment_id' => $enrollment?->id,
            'title' => AiChatConversation::INITIAL_TITLE,
            'is_title_provisional' => true,
            'last_message_at' => now(),
        ];
    }
}
