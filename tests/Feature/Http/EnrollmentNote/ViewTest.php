<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Enums\UserStatus;
use Illuminate\Support\Facades\DB;

/**
 * 受講登録詳細でのメモの表示と、受講登録・作成者の状態との関係。
 */
class ViewTest extends NoteTestCase
{
    public function test_coach_sees_all_notes_newest_first_with_buttons_only_on_own(): void
    {
        $old = $this->noteBy($this->coach, '古いメモ');
        $old->forceFill(['created_at' => now()->subDay()])->save();
        $others = $this->noteBy($this->otherCoach, '新しいメモ');

        $this->actingAs($this->coach)->get(route('enrollments.show', $this->enrollment))
            ->assertOk()
            ->assertSeeInOrder(['新しいメモ', '古いメモ'])
            ->assertSee(route('enrollment-notes.edit', $old))
            ->assertDontSee(route('enrollment-notes.edit', $others));
    }

    public function test_admin_sees_buttons_on_every_note(): void
    {
        $note = $this->noteBy($this->coach);

        $this->actingAs($this->admin)->get(route('enrollments.show', $this->enrollment))
            ->assertSee(route('enrollments.notes.store', $this->enrollment))
            ->assertSee(route('enrollment-notes.edit', $note));
    }

    public function test_student_never_sees_the_section_or_the_body(): void
    {
        $this->noteBy($this->coach, '本人に見せないメモ');

        $this->actingAs($this->student)->get(route('enrollments.show', $this->enrollment))
            ->assertOk()
            ->assertDontSee('コーチメモ')
            ->assertDontSee('本人に見せないメモ');
    }

    public function test_empty_message(): void
    {
        $this->actingAs($this->coach)->get(route('enrollments.show', $this->enrollment))
            ->assertSee('まだメモがありません。');
    }

    public function test_withdrawn_author_name_is_still_shown(): void
    {
        $this->otherCoach->update(['name' => '退会したコーチ']);
        $this->noteBy($this->otherCoach);
        $this->otherCoach->update(['status' => UserStatus::Withdrawn]);
        $this->otherCoach->delete();

        $this->actingAs($this->coach)->get(route('enrollments.show', $this->enrollment))
            ->assertSee('退会したコーチ');
    }

    public function test_query_count_does_not_grow_with_notes(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->coach->fresh())->get(route('enrollments.show', $this->enrollment->id))->assertOk();

            return count(DB::getQueryLog());
        };

        $this->noteBy($this->coach);
        $one = $count();
        foreach (range(1, 5) as $i) {
            $this->noteBy($this->coach);
            $this->noteBy($this->otherCoach);
        }

        $this->assertSame($one, $count());
    }

    public function test_notes_can_be_managed_in_any_enrollment_and_student_status(): void
    {
        foreach (['learning', 'passed', 'failed'] as $status) {
            $this->enrollment->forceFill(['status' => $status])->save();

            $this->actingAs($this->coach)->post(route('enrollments.notes.store', $this->enrollment), ['body' => $status])
                ->assertSessionHas('success');
        }

        foreach ([UserStatus::Graduated, UserStatus::Withdrawn] as $status) {
            $this->student->update(['status' => $status]);

            $this->actingAs($this->admin)->post(route('enrollments.notes.store', $this->enrollment), ['body' => 'x'])
                ->assertSessionHas('success');
        }
    }

    public function test_soft_delete_keeps_notes_and_force_delete_removes_them(): void
    {
        $note = $this->noteBy($this->coach);

        $this->enrollment->delete();
        $this->assertDatabaseHas('enrollment_notes', ['id' => $note->id]);
        $this->actingAs($this->coach)->get(route('enrollment-notes.edit', $note))->assertOk();
        $this->actingAs($this->coach)->post(route('enrollments.notes.store', $this->enrollment->id), ['body' => 'x'])
            ->assertSessionHas('success');

        $this->enrollment->forceDelete();
        $this->assertDatabaseCount('enrollment_notes', 0);
    }
}
