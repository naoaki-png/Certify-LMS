<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Plan;
use App\Models\User;

/**
 * プランマスタの認可ルール。管理画面の全操作は admin のみ。
 * 受講生・コーチは 403(ルートの `role:admin` Middleware と二重で守る)。
 */
class PlanPolicy
{
    public function viewAny(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function view(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function create(User $auth): bool
    {
        return $this->isAdmin($auth);
    }

    public function update(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function delete(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function publish(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function archive(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    public function unarchive(User $auth, Plan $plan): bool
    {
        return $this->isAdmin($auth);
    }

    private function isAdmin(User $auth): bool
    {
        return $auth->role === UserRole::Admin;
    }
}
