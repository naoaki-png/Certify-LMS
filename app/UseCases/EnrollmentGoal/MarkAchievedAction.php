<?php

declare(strict_types=1);

namespace App\UseCases\EnrollmentGoal;

use App\Models\EnrollmentGoal;
use Illuminate\Support\Facades\DB;

/**
 * 個人目標を達成済みにするユースケース。既に達成済みなら何もしない(エラーにせず、達成日時も変えない)。
 */
final class MarkAchievedAction
{
    public function __invoke(EnrollmentGoal $goal): void
    {
        DB::transaction(function () use ($goal) {
            // 二重送信の同時実行で達成日時が上書きされないよう、行をロックして最新の状態で判定する
            $locked = EnrollmentGoal::query()->lockForUpdate()->findOrFail($goal->id);

            if ($locked->isAchieved()) {
                return;
            }

            $locked->forceFill(['achieved_at' => now()])->save();
        });
    }
}
