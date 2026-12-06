<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use App\Models\User;

/**
 * 個人目標(EnrollmentGoal)に対する認可ポリシー。
 *
 * - viewAny: 受講登録詳細の「個人目標」カードを出すかの判定。受講生本人(受講中のみ。修了済みは出さない)/ 担当コーチ / 管理者
 * - create: 受講生本人のみ(引数は親の Enrollment)
 * - update / delete / markAchieved / unmarkAchieved: 目標の持ち主(受講生本人)のみ
 *
 * コーチ・管理者は閲覧専用。修了済みの受講生の操作は、ルートの `active-learning` Middleware が 403 にする。
 */
class EnrollmentGoalPolicy
{
    public function __construct(private readonly EnrollmentPolicy $enrollmentPolicy) {}

    public function viewAny(User $user, Enrollment $enrollment): bool
    {
        if ($user->role === UserRole::Student && $user->status !== UserStatus::InProgress) {
            return false;
        }

        return $this->enrollmentPolicy->view($user, $enrollment);
    }

    public function create(User $user, Enrollment $enrollment): bool
    {
        return $user->role === UserRole::Student
            && $enrollment->user_id === $user->id;
    }

    public function update(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($user, $goal);
    }

    public function delete(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($user, $goal);
    }

    public function markAchieved(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($user, $goal);
    }

    public function unmarkAchieved(User $user, EnrollmentGoal $goal): bool
    {
        return $this->isOwner($user, $goal);
    }

    private function isOwner(User $user, EnrollmentGoal $goal): bool
    {
        return $user->role === UserRole::Student
            && $goal->enrollment->user_id === $user->id;
    }
}
