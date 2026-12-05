<?php

declare(strict_types=1);

namespace App\UseCases\Plan;

use App\Enums\PlanStatus;
use App\Exceptions\Plan\PlanNotDeletableException;
use App\Models\Plan;
use Illuminate\Support\Facades\DB;

/**
 * プランを物理削除するユースケース。削除できるのは「下書き かつ 受講者が 0 人」のプランだけ。
 * 公開中・アーカイブ済みは(受講者がいなくても)削除不可。プラン履歴(user_plan_logs)が残っているプランも、
 * DB の参照制約で 500 になる前に、理由の分かる 409 にする。
 */
final class DestroyAction
{
    /**
     * @throws PlanNotDeletableException 下書き以外 / 受講者がいる / プラン履歴が残っているプラン
     */
    public function __invoke(Plan $plan): void
    {
        match ($plan->status) {
            PlanStatus::Published => throw PlanNotDeletableException::published(),
            PlanStatus::Archived => throw PlanNotDeletableException::archived(),
            PlanStatus::Draft => null,
        };

        if ($plan->users()->exists()) {
            throw PlanNotDeletableException::hasUsers();
        }

        if ($plan->userPlanLogs()->exists()) {
            throw PlanNotDeletableException::hasPlanLogs();
        }

        DB::transaction(fn () => $plan->delete());
    }
}
