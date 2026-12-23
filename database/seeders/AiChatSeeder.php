<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\CertificationStatus;
use App\Enums\EnrollmentStatus;
use App\Models\AiChatConversation;
use App\Models\AiChatMessage;
use App\Models\Enrollment;
use App\Models\Section;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * AI 相談の会話シーダー。
 *
 * - 固定の受講生: 教材から始めた会話 / 教材によらない会話 / AI がエラーになった会話 / 前の月の会話
 * - 別の受講生: 教材によらない会話を 1 件(他人の会話を開けないことの確認用)
 *
 * 依存: UserSeeder → EnrollmentSeeder → ContentSeeder の後に走る前提。
 */
final class AiChatSeeder extends Seeder
{
    public function run(): void
    {
        $student = User::query()->where('email', 'student@certify-lms.test')->first();

        if ($student === null) {
            $this->command?->warn('AiChatSeeder: 固定の受講生がいません。先に UserSeeder を実行してください。');

            return;
        }

        $enrollment = $student->defaultEnrollment ?? $student->enrollments()->where('status', EnrollmentStatus::Learning->value)->first();

        $this->seedSectionConversation($student);

        $this->conversation($student, $enrollment, '1 週間の学習計画の立て方', now()->subDays(2), [
            ['平日は 1 日 1 時間しか取れません。1 週間の計画の立て方を教えてください。', "平日は新しい範囲、週末は復習に分けるのがおすすめです。\n\n1. **月〜木**: 教材を 1 日 1 Section 読む\n2. **金**: その週の演習問題を解く\n3. **土日**: 間違えた問題だけを解き直す"],
        ]);

        $this->conversation($student, $enrollment, '模試で時間が足りないとき', now()->subDay(), [
            ['模試でいつも時間が足りません。どうすればいいですか?', '1 問にかける時間を先に決め、超えたら印を付けて次へ進みましょう。最後にまとめて戻ると、解ける問題を落としにくくなります。'],
            ['時間配分の目安も教えてください。', null],
        ]);

        $this->conversation($student, $enrollment, '過去問は何年分解けばよいか', now()->subDays(20), [
            ['過去問は何年分解けばいいですか?', 'まず直近 3 年分を 2 周するのを目安にしましょう。年数を増やすより、間違えた理由を説明できるようにするほうが効果的です。'],
        ]);

        $other = User::query()
            ->whereKeyNot($student->id)
            ->whereHas('enrollments', fn ($query) => $query->where('status', EnrollmentStatus::Learning->value))
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($other !== null) {
            $this->conversation($other, $other->enrollments()->learning()->first(), '暗記が苦手なときの勉強法', now()->subDays(3), [
                ['用語の暗記が苦手です。コツはありますか?', '用語だけを覚えるより、「何のための仕組みか」と一緒に覚えると残りやすくなります。'],
            ]);
        }
    }

    private function seedSectionConversation(User $student): void
    {
        $section = Section::query()
            ->published()
            ->whereHas('chapter.part.certification', fn ($query) => $query
                ->where('status', CertificationStatus::Published->value)
                ->whereIn('id', $student->enrollments()->learning()->select('certification_id')))
            ->with('chapter.part')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($section === null) {
            return;
        }

        $enrollment = $student->enrollments()->where('certification_id', $section->chapter->part->certification_id)->first();

        $this->conversation($student, $enrollment, $section->title.'の要点', now()->subHour(), [
            ['このセクションの要点を 3 行でまとめて', "- まず用語の意味を押さえる\n- 次に、具体例で手を動かして確かめる\n- 最後に演習問題で、説明できるかを試す"],
            ['どこから復習すればいいですか?', '演習問題で間違えたところに対応する見出しから読み直すのが近道です。'],
        ], $section);
    }

    /**
     * @param list<array{0: string, 1: string|null}> $exchanges 質問と回答。回答が null なら AI のエラー
     */
    private function conversation(User $student, ?Enrollment $enrollment, string $title, Carbon $startedAt, array $exchanges, ?Section $section = null): void
    {
        $lastAt = $startedAt->copy()->addMinutes((count($exchanges) - 1) * 3);

        $conversation = AiChatConversation::factory()->forUser($student)->titled($title)->create([
            'enrollment_id' => $enrollment?->id,
            'section_id' => $section?->id,
            'last_message_at' => $lastAt,
            'created_at' => $startedAt,
            'updated_at' => $lastAt,
        ]);

        foreach ($exchanges as $i => [$question, $answer]) {
            $askedAt = $startedAt->copy()->addMinutes($i * 3);
            $message = AiChatMessage::factory()->forConversation($conversation);

            $message->question($question)->create(['created_at' => $askedAt, 'updated_at' => $askedAt]);

            $answeredAt = $askedAt->copy()->addSeconds(2);
            ($answer === null ? $message->failed() : $message->answer($answer))
                ->create(['created_at' => $answeredAt, 'updated_at' => $answeredAt]);
        }
    }
}
