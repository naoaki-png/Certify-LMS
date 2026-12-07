<?php

declare(strict_types=1);

namespace Tests\Feature\Http\EnrollmentNote;

use App\Models\Certification;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * コーチメモのテストで使う登場人物の組み立て。
 */
abstract class NoteTestCase extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $coach;

    protected User $otherCoach;

    protected User $outsider;

    protected User $student;

    protected Certification $certification;

    protected Enrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->coach = User::factory()->coach()->create();
        $this->otherCoach = User::factory()->coach()->create();
        $this->outsider = User::factory()->coach()->create();
        $this->student = User::factory()->student()->inProgress()->create();
        $this->certification = Certification::factory()->create();
        $this->assign($this->coach);
        $this->assign($this->otherCoach);
        $this->enrollment = Enrollment::factory()->for($this->student)->for($this->certification)->learning()->create();
    }

    protected function assign(User $coach): void
    {
        $this->certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $this->admin->id,
            'assigned_at' => now(),
        ]);
    }

    protected function noteBy(User $author, string $body = '観察メモ'): EnrollmentNote
    {
        return EnrollmentNote::factory()->forEnrollment($this->enrollment)->by($author)->create(['body' => $body]);
    }
}
