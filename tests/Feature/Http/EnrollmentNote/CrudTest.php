<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\EnrollmentNote;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * コーチメモの追加 / 編集 / 削除と入力検証。
 */
class CrudTest extends NoteTestCase
{
    public function test_assigned_coach_and_admin_can_add_a_note_without_notifications(): void
    {
        Notification::fake();
        Mail::fake();

        foreach ([$this->coach, $this->admin] as $author) {
            $this->actingAs($author)->post(route('enrollments.notes.store', $this->enrollment), ['body' => 'メモ'])
                ->assertRedirect(route('enrollments.show', $this->enrollment))
                ->assertSessionHas('success');

            $this->assertDatabaseHas('enrollment_notes', [
                'enrollment_id' => $this->enrollment->id,
                'author_user_id' => $author->id,
            ]);
        }

        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_author_id_cannot_be_forged(): void
    {
        $this->actingAs($this->coach)->post(route('enrollments.notes.store', $this->enrollment), [
            'body' => 'メモ',
            'author_user_id' => $this->otherCoach->id,
        ]);

        $this->assertSame($this->coach->id, EnrollmentNote::sole()->author_user_id);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function bodies(): array
    {
        return [
            '未入力' => ['', false],
            '半角スペースだけ' => ['   ', false],
            '改行だけ' => ["\r\n\r\n", false],
            '全角スペースだけ' => ["\u{3000}\u{3000}", false],
            '2000文字' => [str_repeat('あ', 2000), true],
            '改行を含めて2000文字' => [str_repeat('あ', 999)."\r\n".str_repeat('あ', 1000), true],
            '2001文字' => [str_repeat('あ', 2001), false],
        ];
    }

    /**
     * @dataProvider bodies
     */
    public function test_body_validation_on_add_and_update(string $body, bool $valid): void
    {
        $add = $this->actingAs($this->coach)
            ->from(route('enrollments.show', $this->enrollment))
            ->post(route('enrollments.notes.store', $this->enrollment), ['body' => $body]);
        $valid ? $add->assertSessionHasNoErrors() : $add->assertRedirect(route('enrollments.show', $this->enrollment))->assertSessionHasErrors('body');
        $this->assertDatabaseCount('enrollment_notes', $valid ? 1 : 0);

        $note = $this->noteBy($this->coach, '元の本文');
        $update = $this->actingAs($this->coach)
            ->from(route('enrollment-notes.edit', $note))
            ->patch(route('enrollment-notes.update', $note), ['body' => $body]);
        $valid ? $update->assertSessionHasNoErrors() : $update->assertRedirect(route('enrollment-notes.edit', $note))->assertSessionHasErrors('body');
        $this->assertSame(! $valid, $note->refresh()->body === '元の本文');
    }

    public function test_author_can_edit_and_delete_own_note(): void
    {
        $note = $this->noteBy($this->coach);

        $this->actingAs($this->coach)->get(route('enrollment-notes.edit', $note))->assertOk()->assertSee('観察メモ');

        $this->actingAs($this->coach)->patch(route('enrollment-notes.update', $note), ['body' => '直した本文'])
            ->assertRedirect(route('enrollments.show', $this->enrollment))
            ->assertSessionHas('success');
        $this->assertSame('直した本文', $note->refresh()->body);

        $this->actingAs($this->coach)->delete(route('enrollment-notes.destroy', $note))
            ->assertRedirect(route('enrollments.show', $this->enrollment))
            ->assertSessionHas('success');
        $this->assertDatabaseMissing('enrollment_notes', ['id' => $note->id]);
    }

    public function test_admin_can_edit_and_delete_any_note_keeping_the_author(): void
    {
        $note = $this->noteBy($this->coach);

        $this->actingAs($this->admin)->patch(route('enrollment-notes.update', $note), ['body' => '是正'])
            ->assertSessionHas('success');
        $this->assertSame($this->coach->id, $note->refresh()->author_user_id);

        $this->actingAs($this->admin)->delete(route('enrollment-notes.destroy', $note))->assertSessionHas('success');
        $this->assertDatabaseCount('enrollment_notes', 0);
    }

    public function test_missing_records_return_404(): void
    {
        $this->actingAs($this->coach)->get('/enrollment-notes/unknown/edit')->assertNotFound();
        $this->actingAs($this->coach)->patch('/enrollment-notes/unknown', ['body' => 'x'])->assertNotFound();
        $this->actingAs($this->coach)->delete('/enrollment-notes/unknown')->assertNotFound();
        $this->actingAs($this->coach)->post('/enrollments/unknown/notes', ['body' => 'x'])->assertNotFound();
    }
}
