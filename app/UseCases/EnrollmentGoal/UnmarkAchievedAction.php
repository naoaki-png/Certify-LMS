<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\EnrollmentGoal;
use Illuminate\Support\Facades\DB;

/**
 * 個人目標を未達成に戻すユースケース。達成日時を消す。既に未達成なら何もしない(エラーにしない)。
 */
final class UnmarkAchievedAction
{
    public function __invoke(EnrollmentGoal $goal): void
    {
        DB::transaction(function () use ($goal) {
            $locked = EnrollmentGoal::query()->lockForUpdate()->findOrFail($goal->id);

            if (! $locked->isAchieved()) {
                return;
            }

            $locked->forceFill(['achieved_at' => null])->save();
        });
    }
}
