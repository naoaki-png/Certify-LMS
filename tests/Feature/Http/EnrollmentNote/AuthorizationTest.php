<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\EnrollmentNote;
use App\Models\User;

/**
 * コーチメモの認可。
 */
class AuthorizationTest extends NoteTestCase
{
    private function assertCannotTouch(User $user, EnrollmentNote $note): void
    {
        $this->actingAs($user)->get(route('enrollment-notes.edit', $note))->assertForbidden();
        $this->actingAs($user)->patch(route('enrollment-notes.update', $note), ['body' => '改ざん'])->assertForbidden();
        $this->actingAs($user)->delete(route('enrollment-notes.destroy', $note))->assertForbidden();
        $this->assertSame('観察メモ', $note->refresh()->body);
    }

    private function assertCannotAdd(User $user): void
    {
        $before = EnrollmentNote::count();

        $this->actingAs($user)->post(route('enrollments.notes.store', $this->enrollment), ['body' => 'x'])->assertForbidden();

        $this->assertSame($before, EnrollmentNote::count());
    }

    public function test_assigned_coach_cannot_touch_notes_of_others(): void
    {
        $this->assertCannotTouch($this->coach, $this->noteBy($this->otherCoach));
        $this->assertCannotTouch($this->coach, $this->noteBy($this->admin));
    }

    public function test_student_and_unassigned_coach_are_forbidden(): void
    {
        $note = $this->noteBy($this->coach);

        foreach ([$this->student, $this->outsider] as $user) {
            $this->assertCannotAdd($user);
            $this->assertCannotTouch($user, $note);
        }
    }

    public function test_unassigned_author_loses_access_but_the_note_remains(): void
    {
        $note = $this->noteBy($this->coach);
        $this->certification->coaches()->updateExistingPivot($this->coach->id, ['unassigned_at' => now()]);

        $this->actingAs($this->coach)->get(route('enrollments.show', $this->enrollment))->assertForbidden();
        $this->assertCannotAdd($this->coach);
        $this->assertCannotTouch($this->coach, $note);

        $this->actingAs($this->otherCoach)->get(route('enrollments.show', $this->enrollment))->assertSee('観察メモ');
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $note = $this->noteBy($this->coach);

        $this->post(route('enrollments.notes.store', $this->enrollment), ['body' => 'x'])->assertRedirect(route('login'));
        $this->get(route('enrollment-notes.edit', $note))->assertRedirect(route('login'));
        $this->patch(route('enrollment-notes.update', $note), ['body' => 'x'])->assertRedirect(route('login'));
        $this->delete(route('enrollment-notes.destroy', $note))->assertRedirect(route('login'));
    }
}
