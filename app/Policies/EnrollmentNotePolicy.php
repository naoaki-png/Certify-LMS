<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Enrollment;
use App\Models\EnrollmentNote;
use App\Models\User;

/**
 * コーチメモ(EnrollmentNote)に対する認可ポリシー。受講生はすべて拒否する。
 *
 * - viewAny / create: 管理者、またはその資格の担当コーチ(引数は親の Enrollment)
 * - update / delete: 管理者、または「作成者本人」かつ「今も担当しているコーチ」
 */
class EnrollmentNotePolicy
{
    public function __construct(private readonly EnrollmentPolicy $enrollmentPolicy) {}

    public function viewAny(User $user, Enrollment $enrollment): bool
    {
        return $this->isStaffFor($user, $enrollment);
    }

    public function create(User $user, Enrollment $enrollment): bool
    {
        return $this->isStaffFor($user, $enrollment);
    }

    public function update(User $user, EnrollmentNote $note): bool
    {
        return $this->canManage($user, $note);
    }

    public function delete(User $user, EnrollmentNote $note): bool
    {
        return $this->canManage($user, $note);
    }

    private function canManage(User $user, EnrollmentNote $note): bool
    {
        if ($user->role === UserRole::Admin) {
            return true;
        }

        return $note->author_user_id === $user->id
            && $this->isStaffFor($user, $note->enrollment);
    }

    private function isStaffFor(User $user, Enrollment $enrollment): bool
    {
        return $user->role !== UserRole::Student
            && $this->enrollmentPolicy->view($user, $enrollment);
    }
}
